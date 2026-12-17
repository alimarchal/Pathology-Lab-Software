<?php

namespace App\Services\Accounting\Reports;

use App\Exceptions\AccountingException;
use App\Services\Accounting\ReportScope;

/** Name -> report. The API runs `GET /accounting/reports/{name}`; a later PDF/Excel export calls the same arrays. */
class ReportCatalog
{
    /** @var array<string, array{label: string, params: list<string>}> */
    public const REPORTS = [
        'trial-balance' => ['label' => 'Trial balance', 'params' => ['from', 'to', 'branch_id', 'department_id', 'include_zero']],
        'general-ledger' => ['label' => 'General ledger', 'params' => ['from', 'to', 'account_ids', 'per_account', 'branch_id', 'department_id']],
        'account-statement' => ['label' => 'Account statement', 'params' => ['account_id', 'party_id', 'from', 'to', 'page', 'per_page', 'branch_id', 'department_id']],
        'income-statement' => ['label' => 'Income statement', 'params' => ['from', 'to', 'compare', 'branch_id', 'department_id']],
        'balance-sheet' => ['label' => 'Balance sheet', 'params' => ['as_of', 'branch_id']],
        'cash-flow' => ['label' => 'Cash flow statement', 'params' => ['from', 'to', 'branch_id']],
        'equity-changes' => ['label' => 'Statement of changes in equity', 'params' => ['from', 'to', 'branch_id']],
        'ageing-receivables' => ['label' => 'Receivables ageing', 'params' => ['as_of', 'detail', 'branch_id']],
        'ageing-payables' => ['label' => 'Payables ageing', 'params' => ['as_of', 'detail', 'branch_id']],
        'branch-pnl' => ['label' => 'Branch profit and loss', 'params' => ['from', 'to', 'branch_id']],
        'department-pnl' => ['label' => 'Department profit and loss', 'params' => ['from', 'to', 'branch_id', 'department_id']],
    ];

    public function __construct(
        private readonly TrialBalanceReport $trialBalance, private readonly StatementReport $statement, private readonly IncomeStatementReport $income,
        private readonly BalanceSheetReport $balance, private readonly CashFlowReport $cash, private readonly EquityChangesReport $equity,
        private readonly AgeingReport $ageing, private readonly DimensionPnlReport $pnl,
    ) {}

    /** @param  array<string, mixed>  $p  validated parameters */
    public function run(string $name, ReportScope $s, array $p): array
    {
        $from = $p['from'] ?? now()->startOfMonth()->toDateString();
        $to = $p['to'] ?? now()->toDateString();
        $asOf = $p['as_of'] ?? now()->toDateString();

        return match ($name) {
            'trial-balance' => $this->trialBalance->run($s, $from, $to, (bool) ($p['include_zero'] ?? false)),
            'general-ledger' => $this->statement->general($s, $from, $to, $p['account_ids'] ?? null, (int) ($p['per_account'] ?? 200)),
            'account-statement' => $this->statement->account($s, $p['account_id'], $from, $to, $p['party_id'] ?? null, (int) ($p['page'] ?? 1), (int) ($p['per_page'] ?? 100)),
            'income-statement' => $this->income->run($s, $from, $to, (bool) ($p['compare'] ?? false)),
            'balance-sheet' => $this->balance->run($s, $asOf),
            'cash-flow' => $this->cash->run($s, $from, $to),
            'equity-changes' => $this->equity->run($s, $from, $to),
            'ageing-receivables' => $this->ageing->receivables($s, $asOf, (bool) ($p['detail'] ?? false)),
            'ageing-payables' => $this->ageing->payables($s, $asOf, (bool) ($p['detail'] ?? false)),
            'branch-pnl' => $this->pnl->byBranch($s, $from, $to),
            'department-pnl' => $this->pnl->byDepartment($s, $from, $to),
            default => throw new AccountingException("Unknown report [{$name}].", 'unknown_report', 404),
        };
    }
}
