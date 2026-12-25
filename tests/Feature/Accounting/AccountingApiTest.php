<?php

namespace Tests\Feature\Accounting;

use App\Models\Accounting\Account;
use App\Services\Accounting\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class AccountingApiTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
    }

    private function lines(int $amount = 250): array
    {
        return [
            ['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => $amount],
            ['account_id' => $this->role($this->lab, 'capital'), 'credit' => $amount],
        ];
    }

    private function body(array $extra = []): array
    {
        return $extra + ['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Owner capital', 'lines' => $this->lines()];
    }

    public function test_overview_describes_the_books(): void
    {
        $j = $this->as($this->lab['accountant'])->getJson('/accounting')->assertOk()->json();
        $this->assertTrue($j['enabled']);
        $this->assertSame('PKR', $j['currency']);
        $this->assertSame('open', $j['current_period']['status']);
        $this->assertCount(11, $j['reports']);
        $this->assertTrue($j['can']['journal_post']);
    }

    public function test_draft_then_post_then_reverse_through_the_api(): void
    {
        $a = $this->as($this->lab['accountant']);
        $id = $a->postJson('/accounting/journal-entries', $this->body())->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $update = fn (array $extra = []) => array_merge(['entry_date' => now()->toDateString(), 'description' => 'Owner capital', 'lines' => $this->lines()], $extra);
        $a->putJson("/accounting/journal-entries/{$id}", $update(['lines' => $this->lines(300)]))->assertOk()->assertJsonPath('data.lines.0.debit', '300.00');
        $posted = $a->postJson("/accounting/journal-entries/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted')->json('data');
        $this->assertMatchesRegularExpression('/^JV-MAIN-\d\d-000001$/', $posted['voucher_number']);
        $this->assertSame(1, $posted['chain_seq']);

        // posted entries cannot be edited or deleted, only reversed
        $a->putJson("/accounting/journal-entries/{$id}", $update())->assertStatus(409);
        $a->deleteJson("/accounting/journal-entries/{$id}")->assertStatus(409);

        $rev = $a->postJson("/accounting/journal-entries/{$id}/reverse", ['reason' => 'wrong party'])->assertCreated()->assertJsonPath('data.entry_kind', 'reversal')->json('data');
        $this->assertSame($id, $rev['reversal_of_id']);
        $a->getJson("/accounting/journal-entries/{$id}")->assertJsonPath('data.reversed_by_id', $rev['id']);
        $a->postJson("/accounting/journal-entries/{$id}/reverse", ['reason' => 'again'])->assertStatus(409);

        $this->assertSame('0.00', $this->balance($this->lab, 'capital'));
    }

    public function test_unbalanced_and_one_sided_entries_get_a_clear_422(): void
    {
        $a = $this->as($this->lab['accountant']);
        $r = $a->postJson('/accounting/journal-entries', $this->body(['post' => true, 'lines' => [['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => 10], ['account_id' => $this->role($this->lab, 'capital'), 'credit' => 9]]]));
        $r->assertStatus(422);
        $this->assertSame(0, DB::table('accounting_journal_entries')->count());

        $a->postJson('/accounting/journal-entries', $this->body(['lines' => [['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => 10]]]))->assertStatus(422);
    }

    public function test_posting_needs_its_own_permission(): void
    {
        $user = $this->staff($this->lab, 'Store Keeper');
        $this->grant($user, 'accounting.view', 'accounting.journal_create');

        $id = $this->as($user)->postJson('/accounting/journal-entries', $this->body())->assertCreated()->json('data.id');
        $this->as($user)->postJson('/accounting/journal-entries', $this->body(['post' => true]))->assertForbidden();
        $this->as($user)->postJson("/accounting/journal-entries/{$id}/post")->assertForbidden();
    }

    public function test_a_closed_period_refuses_posting_and_reopening_allows_it(): void
    {
        $a = $this->as($this->lab['accountant']);
        $id = $a->postJson('/accounting/journal-entries', $this->body())->assertCreated()->json('data.id');
        $period = DB::table('accounting_journal_entries')->where('id', $id)->value('accounting_period_id');

        $other = $a->postJson('/accounting/journal-entries', $this->body(['post' => true]))->assertCreated()->json('data.id');
        $this->assertNotNull($other);
        $a->postJson("/accounting/periods/{$period}/close")->assertStatus(409); // a draft is still open in it

        $a->deleteJson("/accounting/journal-entries/{$id}")->assertOk();
        $a->postJson("/accounting/periods/{$period}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $a->postJson('/accounting/journal-entries', $this->body(['post' => true]))->assertStatus(409);

        $a->postJson("/accounting/periods/{$period}/reopen")->assertOk();
        $a->postJson('/accounting/journal-entries', $this->body(['post' => true]))->assertCreated();

        $a->postJson("/accounting/periods/{$period}/close")->assertOk();
        $a->postJson("/accounting/periods/{$period}/lock")->assertOk()->assertJsonPath('data.status', 'locked');
        $a->postJson("/accounting/periods/{$period}/reopen")->assertStatus(409);
    }

    public function test_the_chart_can_be_extended_but_system_accounts_and_dimensions_are_protected(): void
    {
        $a = $this->as($this->lab['accountant']);
        $parent = $this->inLab($this->lab, fn () => Account::query()->where('is_group', true)->where('code', 'like', '5%')->orderByDesc('code')->firstOrFail());

        $new = $a->postJson('/accounting/accounts', ['code' => '5999', 'name' => 'Courier Charges', 'parent_id' => $parent->id])->assertCreated()->json('data');
        $this->assertSame('5999', $new['code']);
        $this->assertSame('EXPENSE', $new['type']);
        $a->postJson('/accounting/accounts', ['code' => '5999', 'name' => 'Dup', 'parent_id' => $parent->id])->assertStatus(422);

        $a->patchJson("/accounting/accounts/{$new['id']}", ['name' => 'Courier & Postage'])->assertOk()->assertJsonPath('data.name', 'Courier & Postage');

        $cash = $this->role($this->lab, 'cash', $this->lab['branch']->id);
        $a->patchJson("/accounting/accounts/{$cash}", ['is_active' => false])->assertStatus(409);

        // role remap needs chart_manage; accountants have it
        $a->putJson('/accounting/roles', ['role' => 'bank_charges', 'account_id' => $new['id']])->assertOk();
        $this->assertSame($new['id'], $this->role($this->lab, 'bank_charges'));
    }

    public function test_list_endpoints_use_explicit_filters_and_reject_unknown_ones(): void
    {
        $this->inLab($this->lab, fn () => app(JournalService::class)->record(['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Findable', 'voucher_type' => 'JV'], $this->lines()));
        $a = $this->as($this->lab['accountant']);

        $a->getJson('/accounting/journal-entries?filter[description]=Findable')->assertOk()->assertJsonCount(1, 'data');
        $a->getJson('/accounting/journal-entries?filter[description]=nothing-like-this')->assertOk()->assertJsonCount(0, 'data');
        $a->getJson('/accounting/journal-entries?filter[password]=x')->assertStatus(400);
        $a->getJson('/accounting/journal-entries?sort=hacker')->assertStatus(400);
        $a->getJson('/accounting/journal-entries?include=company')->assertStatus(400);
        $a->getJson('/accounting/journal-entries?include=lines.account')->assertOk()->assertJsonPath('data.0.lines.0.account.code', fn ($c) => $c !== null);
        $a->getJson('/accounting/accounts?filter[type]=INCOME&filter[is_group]=0')->assertOk();
        $a->getJson('/accounting/accounts?filter[company_id]=x')->assertStatus(400);
        $a->getJson('/accounting/periods?filter[status]=open')->assertOk();
    }

    public function test_supplier_payments_and_voiding_them(): void
    {
        $sup = $this->asSystem(fn () => $this->ins('suppliers', ['company_id' => $this->lab['company']->id, 'code' => 'S1', 'name' => 'Supplier']));
        $o = $this->lab['accountant'];
        $payload = ['branch_id' => $this->lab['branch']->id, 'party_type' => 'supplier', 'entity_id' => $sup, 'direction' => 'pay', 'method' => 'bank_transfer', 'amount' => 75, 'paid_on' => now()->toDateString()];

        $id = $this->as($o)->postJson('/accounting/party-payments', $payload)->assertCreated()->json('data.id');
        $this->assertSame('75.00', number_format((float) -$this->balance($this->lab, 'bank'), 2, '.', ''));
        $this->as($o)->getJson('/accounting/party-payments')->assertOk()->assertJsonCount(1, 'data');

        $this->as($o)->postJson("/accounting/party-payments/{$id}/void", ['reason' => 'wrong supplier'])->assertOk();
        $this->assertSame('0.00', $this->balance($this->lab, 'bank'));
        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
        $this->as($o)->postJson("/accounting/party-payments/{$id}/void", ['reason' => 'again'])->assertStatus(409);
    }

    public function test_bank_account_is_masked_and_reconciliation_needs_matching_balances(): void
    {
        $a = $this->as($this->lab['accountant']);
        $bankAcc = $this->role($this->lab, 'bank');
        $b = collect($a->getJson('/accounting/bank-accounts')->assertOk()->json('data'))->firstWhere('kind', 'bank');
        $b = $a->patchJson("/accounting/bank-accounts/{$b['id']}", ['name' => 'HBL Current', 'bank_name' => 'HBL', 'account_no' => '1234567890123', 'iban' => 'PK36SCBL0000001123456702'])->assertOk()->json('data');
        $this->assertStringNotContainsString('1234567890123', json_encode($b));

        $this->inLab($this->lab, fn () => app(JournalService::class)->record(['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Deposit', 'voucher_type' => 'RV'], [
            ['account_id' => $bankAcc, 'debit' => 500, 'credit' => 0], ['account_id' => $this->role($this->lab, 'capital'), 'debit' => 0, 'credit' => 500]]));

        $open = $a->getJson("/accounting/bank-accounts/{$b['id']}/unreconciled")->assertOk()->json('data');
        $this->assertNotEmpty($open);
        $ids = array_column($open, 'id');

        $a->postJson("/accounting/bank-accounts/{$b['id']}/reconcile", ['statement_date' => now()->toDateString(), 'statement_balance' => 499, 'line_ids' => $ids])->assertStatus(422);
        $a->postJson("/accounting/bank-accounts/{$b['id']}/reconcile", ['statement_date' => now()->toDateString(), 'statement_balance' => 500, 'line_ids' => $ids])->assertCreated();
        $this->assertSame([], $a->getJson("/accounting/bank-accounts/{$b['id']}/unreconciled")->json('data'));
    }

    public function test_changes_are_audited(): void
    {
        $a = $this->as($this->lab['accountant']);
        $id = $a->postJson('/accounting/journal-entries', $this->body(['post' => true]))->assertCreated()->json('data.id');
        $a->postJson("/accounting/journal-entries/{$id}/reverse", ['reason' => 'audit trail'])->assertCreated();

        $actions = DB::table('audit_logs')->where('auditable_id', $id)->get()->map(fn ($r) => json_decode($r->new_values, true)['action'] ?? $r->event)->all();
        $this->assertContains('posted', $actions);
        $this->assertContains('reversed', $actions);
    }

    public function test_the_journal_list_of_all_branches_is_read_from_an_index_without_sorting(): void
    {
        $this->needsPostgres();
        DB::statement('SET LOCAL enable_seqscan = off');
        $plan = collect(DB::select('EXPLAIN SELECT * FROM accounting_journal_entries WHERE company_id = ? ORDER BY entry_date DESC, created_at DESC LIMIT 25', [$this->lab['company']->id]))->pluck('QUERY PLAN')->implode("\n");

        $this->assertStringContainsString('accounting_je_list_idx', $plan);
        $this->assertStringNotContainsString('Sort', $plan);
    }
}
