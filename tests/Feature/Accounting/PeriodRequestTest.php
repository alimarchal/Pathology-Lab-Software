<?php

namespace Tests\Feature\Accounting;

use App\Models\Branch;
use App\Models\User;
use App\Notifications\PeriodRequestDecided;
use App\Notifications\PeriodRequested;
use App\Services\Accounting\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** A month is closed for every branch at once: only someone who works in all of them does it, a branch asks for a late entry. */
class PeriodRequestTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private Branch $lhr;

    private User $main;

    private User $branchAccountant;

    private string $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
        $this->lhr = $this->secondBranch($this->lab);
        $this->main = $this->staff($this->lab, 'Accountant');
        $this->asSystem(fn () => $this->main->grantBranches([$this->lab['branch']->id, $this->lhr->id]));
        $this->branchAccountant = $this->branchStaff($this->lab, 'Accountant', $this->lhr);
        $this->inLab($this->lab, fn () => app(JournalService::class)->record(['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Opening', 'voucher_type' => 'JV'], [
            ['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => 10], ['account_id' => $this->role($this->lab, 'capital'), 'credit' => 10],
        ]));
        $this->period = DB::table('accounting_periods')->where('company_id', $this->lab['company']->id)->value('id');
    }

    private function periodStatus(): string
    {
        return DB::table('accounting_periods')->where('id', $this->period)->value('status');
    }

    private function entry(): array
    {
        return ['branch_id' => $this->lhr->id, 'entry_date' => now()->toDateString(), 'voucher_type' => 'JV', 'description' => 'Late', 'post' => true,
            'lines' => [['account_id' => $this->role($this->lab, 'cash', $this->lhr->id), 'debit' => 5], ['account_id' => $this->role($this->lab, 'capital'), 'credit' => 5]]];
    }

    public function test_only_someone_who_works_in_every_branch_closes_opens_and_locks(): void
    {
        $url = "/accounting/periods/{$this->period}";
        $this->as($this->branchAccountant)->postJson("{$url}/close")->assertForbidden();
        $this->as($this->main)->postJson("{$url}/close")->assertOk();
        $this->as($this->branchAccountant)->postJson("{$url}/reopen")->assertForbidden();
        $this->as($this->branchAccountant)->postJson("{$url}/lock")->assertForbidden();
        $this->assertSame('closed', $this->periodStatus());
        $this->as($this->main)->postJson("{$url}/lock")->assertOk();

        $this->as($this->main)->get('/books/periods')->assertInertia(fn (Assert $p) => $p->where('can.periods_manage', true)->where('can.periods_request', false));
        $this->as($this->branchAccountant)->get('/books/periods')->assertInertia(fn (Assert $p) => $p->where('can.periods_manage', false)->where('can.periods_request', true));
    }

    public function test_a_branch_asks_the_month_is_opened_and_the_entry_is_posted(): void
    {
        Notification::fake();
        $url = "/accounting/periods/{$this->period}";
        $this->as($this->branchAccountant)->postJson("{$url}/requests", ['reason' => 'Rent of Lahore'])->assertStatus(409); // still open
        $this->as($this->main)->postJson("{$url}/close")->assertOk();
        $this->as($this->branchAccountant)->postJson('/accounting/journal-entries', $this->entry())->assertStatus(409);

        $this->as($this->branchAccountant)->postJson("{$url}/requests", ['reason' => ''])->assertUnprocessable();
        $this->as($this->branchAccountant)->postJson("{$url}/requests", ['reason' => 'Rent of Lahore'])->assertCreated()->assertJsonPath('data.branch', $this->lhr->name);
        $this->as($this->branchAccountant)->postJson("{$url}/requests", ['reason' => 'Rent of Lahore'])->assertStatus(409);
        $this->as($this->main)->postJson("{$url}/requests", ['reason' => 'can do it alone'])->assertForbidden();
        Notification::assertSentTo([$this->main, $this->lab['owner']], PeriodRequested::class);
        Notification::assertNotSentTo([$this->lab['accountant'], $this->branchAccountant], PeriodRequested::class);

        $this->as($this->main)->getJson('/accounting/period-requests')->assertOk()->assertJsonPath('data.0.status', 'pending');
        $this->as($this->main)->postJson("{$url}/reopen")->assertOk();
        $this->as($this->branchAccountant)->getJson('/accounting/period-requests')->assertOk()->assertJsonPath('data.0.status', 'opened');
        Notification::assertSentTo($this->branchAccountant, PeriodRequestDecided::class);
        $this->as($this->branchAccountant)->postJson('/accounting/journal-entries', $this->entry())->assertCreated();
    }

    public function test_declining_needs_a_reason_and_the_right_person(): void
    {
        $this->as($this->main)->postJson("/accounting/periods/{$this->period}/close")->assertOk();
        $id = $this->as($this->branchAccountant)->postJson("/accounting/periods/{$this->period}/requests", ['reason' => 'Rent of Lahore'])->assertCreated()->json('data.id');

        $this->as($this->branchAccountant)->postJson("/accounting/period-requests/{$id}/decline", ['note' => 'no way'])->assertForbidden();
        $this->as($this->main)->postJson("/accounting/period-requests/{$id}/decline")->assertUnprocessable();
        $this->as($this->main)->postJson("/accounting/period-requests/{$id}/decline", ['note' => 'Post it this month'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->as($this->main)->postJson("/accounting/period-requests/{$id}/decline", ['note' => 'again'])->assertStatus(409);
        $this->assertSame('closed', $this->periodStatus());
    }

    public function test_requests_stay_inside_the_branch_and_the_company_and_a_locked_month_takes_none(): void
    {
        $url = "/accounting/periods/{$this->period}";
        $this->as($this->main)->postJson("{$url}/close")->assertOk();
        $id = $this->as($this->branchAccountant)->postJson("{$url}/requests", ['reason' => 'Rent of Lahore'])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->getJson('/accounting/period-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->lab['reception'])->getJson('/accounting/period-requests')->assertForbidden();
        $this->as($this->lab['reception'])->postJson("{$url}/requests", ['reason' => 'Rent of Lahore'])->assertForbidden();

        $this->as($this->main)->postJson("{$url}/lock")->assertStatus(409); // a branch is still waiting for an answer
        $this->as($this->main)->postJson("/accounting/period-requests/{$id}/decline", ['note' => 'Post it this month'])->assertOk();
        $this->as($this->main)->postJson("{$url}/lock")->assertOk();
        $this->as($this->lab['accountant'])->postJson("{$url}/requests", ['reason' => 'Too late now'])->assertStatus(409);

        $this->forgetLogin();
        $other = $this->bootAccounting('Other Lab');
        $this->as($other['owner'])->getJson('/accounting/period-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->as($other['owner'])->postJson("/accounting/period-requests/{$id}/decline", ['note' => 'not mine'])->assertNotFound();
    }
}
