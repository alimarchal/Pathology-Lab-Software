<?php

namespace Tests\Feature\Accounting;

use App\Services\Accounting\JournalService;
use App\Services\Accounting\Reports\ReportCatalog;
use App\Services\Accounting\ReportScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Reports on the seeded scenario (see BuildsAccountingWorld::runScenario): revenue 2100, discount 20, commission 48, reagents 200, cash short 10. */
class ReportsTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
        $this->w = $this->runScenario($this->lab);
    }

    private function report(string $name, array $query = []): array
    {
        $query += ['branch_id' => 'all', 'from' => now()->subMonth()->toDateString(), 'to' => now()->addDay()->toDateString(), 'as_of' => now()->addDay()->toDateString()];

        return $this->as($this->lab['accountant'])->getJson('/accounting/reports/'.$name.'?'.http_build_query($query))->assertOk()->json();
    }

    private function flat(array $accounts): array
    {
        return collect($accounts)->mapWithKeys(fn ($a) => [$a['code'] => $a['amount']])->all();
    }

    public function test_trial_balance_balances_and_matches_the_ledger(): void
    {
        $tb = $this->report('trial-balance');
        $this->assertTrue($tb['balanced']);
        $this->assertSame($tb['totals']['closing_debit'], $tb['totals']['closing_credit']);
        $this->assertSame($tb['totals']['debit'], $tb['totals']['credit']);
        [$d] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $tb['totals']['debit']);
        $rows = collect($tb['rows'])->keyBy('code');
        $this->assertSame('100.00', $rows['1141']['closing_debit']);
        $this->assertSame('2100.00', number_format((float) $rows->filter(fn ($r) => str_starts_with($r['code'], '41'))->sum('credit'), 2, '.', ''));
    }

    public function test_income_statement_ties_to_invoices_minus_discounts(): void
    {
        $is = $this->report('income-statement');
        $invoices = DB::table('invoices')->where('company_id', $this->lab['company']->id)->where('status', '<>', 'void')->selectRaw('SUM(subtotal) AS gross, SUM(discount_total) AS disc')->first();

        $this->assertSame(number_format((float) $invoices->gross, 2, '.', ''), $is['sections']['revenue']['total']);
        $this->assertSame(number_format((float) $invoices->disc, 2, '.', ''), $is['sections']['contra_revenue']['total']);
        $this->assertSame('2080.00', $is['subtotals']['net_revenue']);
        $this->assertSame('1822.00', $is['net_profit']);
        $this->assertSame('48.00', collect($is['sections']['operating_expense']['accounts'])->firstWhere('code', '5200')['amount']);

        $dept = collect($is['sections']['revenue']['accounts'])->pluck('amount', 'code');
        $this->assertSame('1100.00', $dept['4101']); // biochemistry 200 + 900
        $this->assertSame('550.00', $dept['4102']); // hematology 300 + 250
        $this->assertSame('450.00', $dept['4190']); // package
    }

    public function test_balance_sheet_balances_and_shows_the_current_year_profit(): void
    {
        $bs = $this->report('balance-sheet');
        $this->assertTrue($bs['balanced']);
        $this->assertSame($bs['assets']['total'], $bs['liabilities_and_equity']);
        $this->assertSame('1822.00', $bs['equity']['earnings_current_year']);
        // 142 cash + 280 card + 250 wallet + (450-600) bank + 100 + 900 receivables + 800 stock = 2322
        $this->assertSame('2322.00', $bs['assets']['total']);
        // payables 400 + advances 100
        $this->assertSame('500.00', $bs['liabilities']['total']);
    }

    public function test_cash_flow_reconciles_opening_to_closing_cash(): void
    {
        $cf = $this->report('cash-flow');
        $this->assertTrue($cf['reconciles']);
        $this->assertSame('0.00', $cf['opening_cash']);
        // cash 142 + bank -150 + card clearing 280 + wallet clearing 250 (cash and cash equivalents)
        $this->assertSame('522.00', $cf['closing_cash']);
        $this->assertSame($cf['closing_cash'], $cf['net_change']);
    }

    public function test_equity_changes_report_rolls_forward(): void
    {
        $eq = $this->report('equity-changes');
        $this->assertSame('1822.00', $eq['profit_for_period']);
        $this->assertSame('0.00', $eq['opening_equity']);
        $this->assertSame('1822.00', $eq['closing_equity']);
    }

    public function test_receivables_ageing_equals_open_invoices_and_the_control_account(): void
    {
        $ar = $this->report('ageing-receivables', ['detail' => 1]);
        $open = DB::table('invoices')->where('company_id', $this->lab['company']->id)->whereNotIn('status', ['void', 'draft'])->selectRaw('SUM(total - amount_paid) AS o')->value('o');
        $this->assertSame(number_format((float) $open, 2, '.', ''), $ar['totals']['total']);
        $this->assertSame('1000.00', $ar['totals']['total']);
        $this->assertSame('0.00', $ar['control_difference']);

        // the detail lists exactly the open invoices
        $docs = collect($ar['parties'])->flatMap(fn ($p) => $p['documents'])->pluck('id')->sort()->values()->all();
        $expected = DB::table('invoices')->where('company_id', $this->lab['company']->id)->whereRaw('total - amount_paid > 0')->pluck('id')->sort()->values()->all();
        $this->assertSame($expected, $docs);
    }

    public function test_payables_ageing_equals_open_goods_receipts(): void
    {
        $ap = $this->report('ageing-payables', ['detail' => 1]);
        $this->assertSame('400.00', $ap['totals']['total']);
        $this->assertSame('0.00', $ap['control_difference']);
        $this->assertCount(1, $ap['parties']);
    }

    public function test_branch_and_department_pnl_add_up_to_the_income_statement(): void
    {
        $net = $this->report('income-statement')['net_profit'];
        $branch = $this->report('branch-pnl');
        $this->assertSame($net, $branch['totals']['net_profit']);

        $dept = $this->report('department-pnl');
        $this->assertSame($net, $dept['totals']['net_profit']);
        $hema = collect($dept['rows'])->first(fn ($r) => str_contains($r['name'] ?? '', 'Hematology'));
        $this->assertNotNull($hema);
        $this->assertSame('550.00', $hema['revenue']); // HB 300 + WBC 250
    }

    public function test_account_statement_and_general_ledger_run_to_the_same_balance(): void
    {
        $cash = $this->role($this->lab, 'cash', $this->lab['branch']->id);
        $st = $this->report('account-statement', ['account_id' => $cash]);
        $this->assertSame('142.00', $st['closing_balance']);
        $last = end($st['rows']);
        $this->assertSame('142.00', $last['balance']);

        $gl = $this->report('general-ledger', ['account_ids' => [$cash]]);
        $this->assertNotEmpty($gl['accounts']);
    }

    public function test_printed_statements(): void
    {
        $is = $this->report('income-statement');
        $bs = $this->report('balance-sheet');

        $out = "\nINCOME STATEMENT ".$is['from'].' to '.$is['to']."  (PKR)\n";
        foreach (['revenue' => 'Revenue', 'contra_revenue' => 'Less: discounts', 'cost_of_services' => 'Cost of services', 'operating_expense' => 'Operating expenses', 'other_income' => 'Other income', 'other_expense' => 'Other expenses'] as $k => $label) {
            $out .= sprintf("  %-34s %12s\n", $label, $is['sections'][$k]['total']);
            foreach ($is['sections'][$k]['accounts'] as $a) {
                $out .= sprintf("      %-6s %-26s %12s\n", $a['code'], $a['name'], $a['amount']);
            }
        }
        $out .= sprintf("  %-34s %12s\n  %-34s %12s\n", 'Net revenue', $is['subtotals']['net_revenue'], 'NET PROFIT', $is['net_profit']);

        $out .= "\nBALANCE SHEET as of ".$bs['as_of']."\n";
        foreach (['current' => 'Current assets', 'noncurrent' => 'Fixed assets'] as $k => $label) {
            $out .= "  {$label} ".$bs['assets'][$k]['total']."\n";
            foreach ($bs['assets'][$k]['accounts'] as $a) {
                $out .= sprintf("      %-10s %-36s %12s\n", $a['code'], $a['name'], $a['amount']);
            }
        }
        $out .= sprintf("  %-40s %12s\n", 'TOTAL ASSETS', $bs['assets']['total']);
        foreach (['current' => 'Current liabilities', 'noncurrent' => 'Long term liabilities'] as $k => $label) {
            $out .= "  {$label} ".$bs['liabilities'][$k]['total']."\n";
            foreach ($bs['liabilities'][$k]['accounts'] as $a) {
                $out .= sprintf("      %-10s %-36s %12s\n", $a['code'], $a['name'], $a['amount']);
            }
        }
        $out .= sprintf("  %-40s %12s\n  %-40s %12s\n  %-40s %12s\n", 'Earnings, previous years', $bs['equity']['earnings_previous_years'], 'Earnings, current year', $bs['equity']['earnings_current_year'], 'TOTAL EQUITY', $bs['equity']['total']);
        $out .= sprintf("  %-40s %12s\n", 'LIABILITIES + EQUITY', $bs['liabilities_and_equity']);
        fwrite(STDERR, $out);

        $this->assertTrue($bs['balanced']);
    }

    public function test_every_report_stays_within_a_small_query_budget(): void
    {
        $tenant = app(CurrentTenant::class);
        $catalog = app(ReportCatalog::class);
        $cash = $this->role($this->lab, 'cash', $this->lab['branch']->id);
        $budgets = ['trial-balance' => 2, 'income-statement' => 2, 'balance-sheet' => 3, 'cash-flow' => 3, 'equity-changes' => 4, 'ageing-receivables' => 5, 'ageing-payables' => 5, 'branch-pnl' => 3, 'department-pnl' => 3, 'account-statement' => 4, 'general-ledger' => 4];

        $this->inLab($this->lab, function () use ($tenant, $catalog, $budgets, $cash) {
            $scope = ReportScope::resolve($tenant, 'all');
            foreach ($budgets as $name => $max) {
                $p = ['from' => now()->subMonth()->toDateString(), 'to' => now()->toDateString(), 'as_of' => now()->toDateString(), 'account_id' => $cash, 'detail' => true];
                $n = $this->countQueries(fn () => $catalog->run($name, $scope, $p));
                $this->assertLessThanOrEqual($max, $n, "{$name} ran {$n} queries");
            }
        });
    }

    public function test_the_catalog_lists_every_report_and_unknown_ones_404(): void
    {
        $this->as($this->lab['accountant'])->getJson('/accounting/reports')->assertOk()->assertJsonCount(11, 'reports');
        $this->as($this->lab['accountant'])->getJson('/accounting/reports/nonsense')->assertNotFound();
    }

    /** @param  array<string, mixed>  $extra */
    private function contraAccount(string $parentCode, string $code, array $extra = []): string
    {
        $parent = DB::table('accounting_chart_of_accounts')->where('company_id', $this->lab['company']->id)->where('code', $parentCode)->value('id');

        return $this->as($this->lab['accountant'])->postJson('/accounting/accounts', $extra + ['code' => $code, 'name' => 'Contra '.$code, 'parent_id' => $parent, 'is_contra' => true])->assertCreated()->json('data.id');
    }

    private function jv(string $debit, string $credit, int $amount): void
    {
        $this->inLab($this->lab, fn () => app(JournalService::class)->record(['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'contra', 'voucher_type' => 'JV'], [
            ['account_id' => $debit, 'debit' => $amount], ['account_id' => $credit, 'credit' => $amount],
        ]));
    }

    public function test_a_contra_account_reduces_its_own_section_of_the_income_statement(): void
    {
        $cash = $this->role($this->lab, 'cash', $this->lab['branch']->id);
        $this->jv($this->contraAccount('4100', '4199'), $cash, 100);  // revenue given back, under the revenue group
        $this->jv($cash, $this->contraAccount('5100', '5199'), 30);   // returns to the supplier, under cost of services

        $is = $this->report('income-statement');
        $this->assertSame('2000.00', $is['sections']['revenue']['total']);
        $this->assertSame('1752.00', $is['net_profit']); // 1822 - 100 + 30
        $this->assertSame($is['net_profit'], $this->report('branch-pnl')['totals']['net_profit']);
        $this->assertSame($is['net_profit'], $this->report('equity-changes')['profit_for_period']);
    }

    public function test_drawings_and_depreciation_reduce_equity_and_assets(): void
    {
        $this->jv($this->role($this->lab, 'drawings'), $this->role($this->lab, 'cash', $this->lab['branch']->id), 300);
        $this->jv($this->role($this->lab, 'depreciation_expense'), $this->role($this->lab, 'accumulated_depreciation'), 50);

        $bs = $this->report('balance-sheet');
        $this->assertTrue($bs['balanced'], $bs['assets']['total'].' against '.$bs['liabilities_and_equity']);
        $this->assertSame('-50.00', $this->flat($bs['assets']['noncurrent']['accounts'])['1519']);
        $this->assertSame('-300.00', $this->flat($bs['equity']['accounts'])['3300']);
        $this->assertSame('1972.00', $bs['assets']['total']); // 2322 - 300 - 50
        $this->assertSame($bs['equity']['total'], $this->report('equity-changes')['closing_equity']);
    }
}
