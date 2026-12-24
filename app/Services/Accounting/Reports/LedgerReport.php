<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;
use App\Support\Lab\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Base of the financial reports. Every report is built from ONE aggregate query over accounting_journal_entry_lines (posted lines only,
 * covered by the partial indexes on company/account/date, company/branch/date and company/department/date), scoped to the company and the
 * branches the reader may see. They return plain arrays (JSON for the API, input for a later PDF/Excel export). Money is strings with 2 decimals.
 */
abstract class LedgerReport
{
    /** Posted lines of the scope joined to their account and account type. */
    protected function lines(ReportScope $s, string $alias = 'l'): Builder
    {
        $q = DB::table("accounting_journal_entry_lines as {$alias}")
            ->join('accounting_chart_of_accounts as a', fn ($j) => $j->on('a.id', '=', "{$alias}.account_id")->on('a.company_id', '=', "{$alias}.company_id"))
            ->join('accounting_account_types as t', 't.id', '=', 'a.account_type_id')
            ->where("{$alias}.company_id", $s->companyId)->where("{$alias}.is_posted", true);

        if ($s->branchIds !== null) {
            $q->whereIn("{$alias}.branch_id", $s->branchIds);
        }
        if ($s->departmentId !== null) {
            $q->where("{$alias}.department_id", $s->departmentId);
        }

        return $q;
    }

    /**
     * Posted lines of the scope with NO joins, to aggregate per account first and join the (tiny) chart of accounts afterwards.
     * Joining first made PostgreSQL hash-join and sort every line (430k rows at 2M lines, 16 MB spilled to disk per worker); aggregating first streams
     * the (company, account, branch, date) covering index in order and joins 74 rows.
     */
    protected function linesByAccount(ReportScope $s, string $alias = 'l'): Builder
    {
        $q = DB::table("accounting_journal_entry_lines as {$alias}")->where("{$alias}.company_id", $s->companyId)->where("{$alias}.is_posted", true);

        if ($s->branchIds !== null) {
            $q->whereIn("{$alias}.branch_id", $s->branchIds);
        }
        if ($s->departmentId !== null) {
            $q->where("{$alias}.department_id", $s->departmentId);
        }

        return $q;
    }

    protected function date(string $value): string
    {
        return CarbonImmutable::parse($value)->toDateString();
    }

    protected function cents(mixed $v): int
    {
        return Money::cents($v);
    }

    protected function fmt(int $cents): string
    {
        return Money::fmt($cents);
    }

    /** Natural-balance amount of an account in cents: debit-normal accounts debit-credit, credit-normal accounts credit-debit. */
    protected function natural(string $normalBalance, int $debitMinusCredit): int
    {
        return $normalBalance === 'debit' ? $debitMinusCredit : -$debitMinusCredit;
    }

    /**
     * Amount of an account in cents as its statement section counts it: income, liabilities and equity credit-debit, the rest debit-credit. A contra
     * account (drawings, accumulated depreciation, a return under revenue) is negative there and so reduces its section.
     */
    protected function inSection(string $section, int $debitMinusCredit): int
    {
        return in_array($section, ['revenue', 'other_income', 'current_liability', 'noncurrent_liability', 'equity'], true) ? -$debitMinusCredit : $debitMinusCredit;
    }

    /** First day of the financial year that contains $asOf (Pakistan default: 1 July). */
    protected function fiscalYearStart(string $companyId, string $asOf): string
    {
        $setting = DB::table('settings')->where('company_id', $companyId)->where('key', 'accounting.fiscal_year_start_month')->whereNull('branch_id')->value('value');
        $month = (int) (json_decode((string) $setting, true) ?: config('accounting.fiscal_year_start_month', 7));
        $month = max(1, min(12, $month));
        $d = CarbonImmutable::parse($asOf);
        $year = $d->month >= $month ? $d->year : $d->year - 1;

        return CarbonImmutable::create($year, $month, 1)->toDateString();
    }

    /** @param  array<string, mixed>  $report */
    protected function withScope(array $report, ReportScope $s): array
    {
        return ['currency' => config('accounting.currency', 'PKR'), 'branch_ids' => $s->branchIds, 'department_id' => $s->departmentId] + $report;
    }
}
