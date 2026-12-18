<?php

namespace Tests\Feature\Accounting;

use App\Models\Accounting\BankAccount;
use App\Models\Rbac\Role;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\LedgerChainService;
use App\Support\Rbac\DefaultRoles;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Security review 2: per-line branch scope, separate void permission, encrypted bank numbers, optional HMAC chain seal. */
class SecurityReview2Test extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting('Review2 Lab');
    }

    private function journalBody(?string $lineBranch, bool $post = true): array
    {
        $cash = $this->role($this->lab, 'cash', $this->lab['branch']->id);
        $capital = $this->role($this->lab, 'capital');

        return ['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'line branch', 'post' => $post, 'lines' => [
            ['account_id' => $cash, 'debit' => 500, 'branch_id' => $lineBranch],
            ['account_id' => $capital, 'credit' => 500, 'branch_id' => $lineBranch],
        ]];
    }

    public function test_a_branch_a_accountant_cannot_post_a_line_to_branch_b(): void
    {
        $b = $this->secondBranch($this->lab);
        $limited = $this->branchStaff($this->lab, 'Accountant', $this->lab['branch']);

        $this->as($limited)->postJson('/accounting/journal-entries', $this->journalBody($b->id))->assertForbidden();
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('company_id', $this->lab['company']->id)->count());

        // own branch lines are fine
        $this->as($limited)->postJson('/accounting/journal-entries', $this->journalBody($this->lab['branch']->id))->assertCreated();
    }

    public function test_the_same_check_guards_a_draft_update(): void
    {
        $b = $this->secondBranch($this->lab);
        $limited = $this->branchStaff($this->lab, 'Accountant', $this->lab['branch']);
        $id = $this->as($limited)->postJson('/accounting/journal-entries', $this->journalBody($this->lab['branch']->id, false))->assertCreated()->json('data.id');
        $body = $this->journalBody($b->id, false);
        unset($body['branch_id']);

        $this->as($limited)->putJson("/accounting/journal-entries/{$id}", $body)->assertForbidden();
        $this->as($this->lab['owner'])->putJson("/accounting/journal-entries/{$id}", $body)->assertOk(); // a company-wide user may
    }

    public function test_voiding_a_payment_needs_its_own_permission(): void
    {
        $sup = $this->asSystem(fn () => $this->ins('suppliers', ['company_id' => $this->lab['company']->id, 'code' => 'S1', 'name' => 'Supplier']));
        $payload = ['branch_id' => $this->lab['branch']->id, 'party_type' => 'supplier', 'entity_id' => $sup, 'direction' => 'pay', 'method' => 'cash', 'amount' => 75, 'paid_on' => now()->toDateString()];
        $clerk = $this->staff($this->lab, 'Store Keeper');
        $this->grant($clerk, 'accounting.view', 'accounting.payments_create');

        $id = $this->as($clerk)->postJson('/accounting/party-payments', $payload)->assertCreated()->json('data.id');
        $this->as($clerk)->postJson("/accounting/party-payments/{$id}/void", ['reason' => 'oops'])->assertForbidden();

        $this->grant($clerk, 'accounting.payments_void');
        $this->as($clerk)->postJson("/accounting/party-payments/{$id}/void", ['reason' => 'oops'])->assertOk();
    }

    public function test_the_upgrade_gives_untouched_accountants_the_void_permission_and_leaves_customised_roles_alone(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->lab['company']->id);
        $role = Role::query()->where('company_id', $this->lab['company']->id)->where('name', 'Accountant')->firstOrFail();
        $this->assertTrue($role->hasPermissionTo('accounting.payments_void'), 'a fresh Accountant has it');
        $role->revokePermissionTo('accounting.payments_void');
        $registrar->forgetCachedPermissions();

        DefaultRoles::upgradeExisting($this->lab['company']->id);
        $registrar->setPermissionsTeamId($this->lab['company']->id);
        $this->assertTrue($role->fresh()->hasPermissionTo('accounting.payments_void'), 'untouched role gains it');

        // customised: an admin removed something else -> not overwritten
        $other = $role->permissions()->pluck('name')->first(fn ($n) => ! in_array($n, PermissionCatalog::INTRODUCED, true));
        $role->revokePermissionTo(['accounting.payments_void', $other]);
        $registrar->forgetCachedPermissions();
        DefaultRoles::upgradeExisting($this->lab['company']->id);
        $registrar->setPermissionsTeamId($this->lab['company']->id);
        $this->assertFalse($role->fresh()->hasPermissionTo('accounting.payments_void'));
        $registrar->setPermissionsTeamId(null);
    }

    public function test_bank_account_numbers_are_encrypted_at_rest_and_shown_masked(): void
    {
        $id = (string) DB::table('accounting_bank_accounts')->where('company_id', $this->lab['company']->id)->value('id');
        $this->inLab($this->lab, fn () => BankAccount::query()->findOrFail($id)->update(['account_no' => '0123456789012', 'iban' => 'PK36SCBL0000001123456702']));

        $raw = DB::table('accounting_bank_accounts')->where('id', $id)->first();
        $this->assertStringNotContainsString('0123456789012', (string) $raw->account_no);
        $this->assertStringNotContainsString('PK36SCBL', (string) $raw->iban);
        $this->assertSame('0123456789012', $this->inLab($this->lab, fn () => BankAccount::query()->findOrFail($id)->account_no));

        $list = $this->as($this->lab['accountant'])->getJson('/accounting/bank-accounts')->assertOk();
        $this->assertStringNotContainsString('0123456789012', $list->getContent());
        $this->assertStringContainsString('9012', $list->getContent());
    }

    private function entry(int $amount = 100): object
    {
        return $this->inLab($this->lab, fn () => app(JournalService::class)->record(['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Chain', 'voucher_type' => 'JV'], [
            ['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => $amount, 'credit' => 0],
            ['account_id' => $this->role($this->lab, 'capital'), 'debit' => 0, 'credit' => $amount],
        ]));
    }

    public function test_enabling_the_hmac_key_keeps_the_old_chain_valid_and_seals_new_entries_with_it(): void
    {
        $chain = app(LedgerChainService::class);
        $old = $this->entry(100);
        $this->assertSame([], $chain->verify($this->lab['company']->id)['problems']);

        config(['accounting.ledger_hmac_key' => 'a-long-random-secret']);
        $new = $this->entry(200);
        $this->assertSame([], $chain->verify($this->lab['company']->id)['problems']);
        $this->assertSame(2, (int) DB::table('accounting_ledger_heads')->where('company_id', $this->lab['company']->id)->value('hmac_from_seq'));
        $this->assertNotSame($new->entry_hash, hash('sha256', 'x'));

        // an attacker without the key who rewrites the newest entry with plain SHA-256 is caught
        $entry = (array) DB::table('accounting_journal_entries')->where('id', $new->id)->first();
        $lines = DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $new->id)->orderBy('line_no')->get()->all();
        $this->assertNotSame($chain->hash($entry, $lines, (string) $entry['previous_hash'], false), $new->entry_hash);

        // without the key the HMAC-sealed part cannot be verified (reported, never silently accepted)
        config(['accounting.ledger_hmac_key' => null]);
        $this->assertStringContainsString('ACCOUNTING_LEDGER_HMAC_KEY', implode(' ', $chain->verify($this->lab['company']->id)['problems']));
        $this->assertNotNull($old);
    }
}
