<?php

namespace Tests\Feature\Accounting;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Billing\Payment;
use App\Services\Accounting\AutoPoster;
use App\Services\Lab\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** A company provisioned the production way is on the books from the first minute: chart, role mapping, period, and money events post. */
class FreshCompanyBooksTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private function provisioned(string $name): array
    {
        return app(CreateCompanyWithDefaults::class)->handle(
            ['name' => $name], ['owner_name' => 'O', 'owner_email' => strtolower(str_replace(' ', '', $name)).'@x.test', 'owner_password' => 'secret-password'],
        );
    }

    public function test_onboarding_seeds_chart_roles_and_current_period(): void
    {
        $lab = $this->provisioned('Fresh Books Lab');
        $id = $lab['company']->id;

        $this->assertGreaterThan(30, DB::table('accounting_chart_of_accounts')->where('company_id', $id)->count());
        $this->assertGreaterThan(5, DB::table('accounting_account_roles')->where('company_id', $id)->count());
        $this->assertTrue(DB::table('accounting_account_roles')->where('company_id', $id)->where('role', 'cash')->where('branch_id', $lab['branch']->id)->exists());
        $this->assertSame(1, DB::table('accounting_periods')->where('company_id', $id)->where('status', 'open')->where('starts_on', '<=', now()->toDateString())->where('ends_on', '>=', now()->toDateString())->count());
        $this->assertTrue(app(AutoPoster::class)->active($id));
    }

    public function test_provisioning_is_idempotent_and_isolated_per_company(): void
    {
        $a = $this->provisioned('Idem Lab A');
        $b = $this->provisioned('Idem Lab B');
        $before = DB::table('accounting_chart_of_accounts')->where('company_id', $a['company']->id)->count();

        $this->assertSame(0, Artisan::call('lab:seed-chart', ['company' => $a['company']->slug]));
        $this->assertSame($before, DB::table('accounting_chart_of_accounts')->where('company_id', $a['company']->id)->count());
        $this->assertSame($before, DB::table('accounting_chart_of_accounts')->where('company_id', $b['company']->id)->count());
        $this->assertSame(1, DB::table('accounting_periods')->where('company_id', $a['company']->id)->count());
        // company B's accounts belong to B only
        $this->assertSame(0, DB::table('accounting_chart_of_accounts')->where('company_id', $b['company']->id)->whereIn('id', DB::table('accounting_chart_of_accounts')->where('company_id', $a['company']->id)->pluck('id'))->count());
    }

    public function test_fresh_company_posts_invoice_payment_and_refund_and_trial_balance_balances(): void
    {
        $this->provisionAccounting = true;
        $lab = $this->bootLab('Posting Lab');
        $companyId = $lab['company']->id;
        $this->openShift($lab);

        $order = $this->placeOrder($lab, ['items' => [['type' => 'test', 'id' => $lab['wbc']->id]], 'payments' => [['method' => 'cash', 'amount' => 250]]]);
        $invoiceId = $order['invoice']['id'];
        $payment = $this->asSystem(fn () => Payment::query()->where('invoice_id', $invoiceId)->firstOrFail());
        $this->inLab($lab, fn () => app(PaymentService::class)->refund($payment, 10000, 'cash', 'test repeated', $lab['reception'], $lab['manager']));
        $refundId = (string) DB::table('refunds')->where('company_id', $companyId)->value('id');

        foreach (['invoice' => $invoiceId, 'payment' => $payment->id, 'refund' => $refundId] as $type => $id) {
            $this->assertSame(1, DB::table('accounting_journal_entries')->where('company_id', $companyId)->where('source_type', $type)->where('source_id', $id)->count(), "{$type} reached the books");
        }

        [$debit, $credit] = $this->ledgerTotals($lab);
        $this->assertNotSame('0.00', $debit);
        $this->assertSame($debit, $credit, 'trial balance balances');
        $this->assertSame('150.00', $this->balance($lab, 'cash', $lab['branch']->id), 'cash drawer: 250 in, 100 out');
    }

    public function test_bare_database_company_creation_gives_the_owner_a_working_first_login(): void
    {
        $lab = $this->provisioned('First Login Lab');

        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();
        $this->get('/settings')->assertOk();
        $this->get('/books')->assertOk();
        $this->assertGreaterThan(50, DB::table('permissions')->count());
        $this->assertTrue(DB::table('roles')->where('company_id', $lab['company']->id)->where('name', 'Owner')->exists());
    }
}
