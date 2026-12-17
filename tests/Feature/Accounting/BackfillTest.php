<?php

namespace Tests\Feature\Accounting;

use App\Services\Accounting\ChartSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class BackfillTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    public function test_history_created_before_the_chart_is_posted_once_and_matches_live_posting(): void
    {
        // two identical labs: A is booked live, B has its history backfilled afterwards
        $live = $this->bootAccounting('Live Lab');
        $this->runScenario($live);

        $this->forgetLogin();
        $late = $this->bootLab('Late Lab');
        $late['accountant'] = $this->staff($late, 'Accountant');
        $late['store'] = $this->staff($late, 'Store Keeper');
        $this->runScenario($late);
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('company_id', $late['company']->id)->count());

        // refuses until a chart exists
        $this->assertSame(1, Artisan::call('accounting:backfill', ['company' => $late['company']->id]));

        $this->assertSame(0, Artisan::call('lab:seed-chart', ['company' => $late['company']->slug]));
        $this->assertSame(0, Artisan::call('accounting:backfill', ['company' => $late['company']->id]));

        $count = DB::table('accounting_journal_entries')->where('company_id', $late['company']->id)->count();
        $this->assertGreaterThan(10, $count);

        // second run posts nothing new
        $this->assertSame(0, Artisan::call('accounting:backfill', ['company' => $late['company']->id]));
        $this->assertSame($count, DB::table('accounting_journal_entries')->where('company_id', $late['company']->id)->count());
        $this->assertStringContainsString('0 entries posted', Artisan::output());

        // same economics as the live lab: every role balance equals
        foreach (['ar', 'ar_corporate', 'customer_advances', 'commission_payable', 'inventory', 'ap', 'discount_allowed', 'cash_over_short', 'reagent_expense', 'commission_expense', 'card_clearing', 'wallet', 'bank'] as $role) {
            $this->assertSame($this->balance($live, $role), $this->balance($late, $role), "role {$role}");
        }
        $this->assertSame($this->balance($live, 'cash', $live['branch']->id, null, true), $this->balance($late, 'cash', $late['branch']->id, null, true));

        [$d, $c] = $this->ledgerTotals($late);
        $this->assertSame($d, $c);
        $this->assertSame(0, Artisan::call('accounting:verify-ledger', ['company' => $late['company']->id]));
    }

    public function test_it_only_touches_the_named_company(): void
    {
        $a = $this->bootLab('Lab A');
        $this->forgetLogin();
        $b = $this->bootLab('Lab B');
        app(ChartSeeder::class)->seed($a['company']->id);
        app(ChartSeeder::class)->seed($b['company']->id);
        $this->openShift($b);
        $this->placeOrder($b, []);
        DB::table('accounting_journal_entries')->where('company_id', $b['company']->id)->count();

        // wipe B's postings through a fresh lab-B run: simply check A got nothing from B
        Artisan::call('accounting:backfill', ['company' => $a['company']->id]);
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('company_id', $a['company']->id)->count());
    }

    public function test_it_fails_for_an_unknown_company(): void
    {
        $this->assertSame(1, Artisan::call('accounting:backfill', ['company' => 'no-such-company']));
    }
}
