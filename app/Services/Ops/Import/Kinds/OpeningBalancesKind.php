<?php

namespace App\Services\Ops\Import\Kinds;

use App\Exceptions\AccountingException;
use App\Models\Party\Patient;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\PartyService;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\RowResult;
use App\Support\Lab\Money;
use Illuminate\Support\Facades\DB;

/**
 * Opening balances as ONE balanced, posted journal entry (entry_kind "opening") dated the go-live date. Receivables per patient / corporate /
 * insurer / referrer, payables per supplier, cash and bank, inventory and equity are just lines on accounts of the chart; a line that names a
 * party is posted against that party's sub-ledger. Unbalanced input is refused: nothing is posted. One opening entry per company.
 */
class OpeningBalancesKind extends BaseKind
{
    /** @var array<string, array{id: string, name: string, is_group: bool, is_active: bool}> */
    private array $accounts = [];

    private bool $alreadyPosted = false;

    public function key(): string
    {
        return 'opening_balances';
    }

    public function label(): string
    {
        return 'Opening balances';
    }

    public function permission(): string
    {
        return 'accounting.opening_balances';
    }

    public function entity(): string
    {
        return 'opening_balance';
    }

    public function fields(): array
    {
        return [
            'account' => ['label' => 'Account (code)', 'required' => true, 'aliases' => ['account_code', 'code', 'account_name', 'ledger', 'gl_account'], 'hint' => 'Code (or exact name) of an account in your chart'],
            'debit' => ['label' => 'Debit', 'required' => false, 'aliases' => ['dr', 'debit_amount', 'debit_balance'], 'hint' => 'Amount owed TO you / assets / expenses'],
            'credit' => ['label' => 'Credit', 'required' => false, 'aliases' => ['cr', 'credit_amount', 'credit_balance'], 'hint' => 'Amount YOU owe / liabilities / equity'],
            'party_type' => ['label' => 'Party type', 'required' => false, 'aliases' => ['partytype', 'type'], 'hint' => 'patient, corporate, insurer, supplier or referrer (only for receivable / payable lines)'],
            'party' => ['label' => 'Party', 'required' => false, 'aliases' => ['party_code', 'party_ref', 'customer', 'supplier', 'mrn'], 'hint' => 'Patient MRN or old MRN; corporate / insurer / supplier / referrer code'],
            'description' => ['label' => 'Description', 'required' => false, 'aliases' => ['narration', 'memo', 'note', 'remarks'], 'hint' => ''],
        ];
    }

    public function template(): array
    {
        return [
            ['account', 'debit', 'credit', 'party_type', 'party', 'description'],
            ['1010', '150000', '', '', '', 'Cash in hand at go-live'],
            ['1100', '48000', '', 'patient', 'OLD-1001', 'Unpaid invoices'],
            ['2010', '', '72000', 'supplier', 'SUP-001', 'Owed to supplier'],
            ['3000', '', '126000', '', '', 'Opening balance equity (balances the entry)'],
        ];
    }

    public function prepare(ImportContext $ctx): void
    {
        $this->accounts = [];
        foreach (DB::table('accounting_chart_of_accounts')->where('company_id', $ctx->companyId)->get(['id', 'code', 'name', 'is_group', 'is_active']) as $a) {
            $info = ['id' => $a->id, 'name' => $a->name, 'is_group' => (bool) $a->is_group, 'is_active' => (bool) $a->is_active];
            $this->accounts['c:'.mb_strtolower($a->code)] = $info;
            $this->accounts['n:'.mb_strtolower($a->name)] = $info;
        }
        $this->alreadyPosted = DB::table('accounting_journal_entries')->where('company_id', $ctx->companyId)->where('entry_kind', 'opening')->exists();
    }

    private static function amount(?string $v): ?int
    {
        if ($v === null) {
            return 0;
        }
        $clean = str_replace([',', ' '], '', $v);
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $clean)) {
            return null;
        }

        return Money::cents($clean);
    }

    public function validate(array $row, int $line, ImportContext $ctx): RowResult
    {
        $r = new RowResult($line);
        if ($this->alreadyPosted) {
            $r->status = 'already_imported';
            $r->warnings[] = 'Opening balances were already posted for this company. Reverse that entry in Accounting > Journal first if it has to be redone.';

            return $r;
        }
        if (! app(AccountRoles::class)->active($ctx->companyId)) {
            $r->error('Accounting is not set up for this company (no chart of accounts). Run: php artisan lab:seed-chart');

            return $r;
        }

        $key = mb_strtolower((string) $row['account']);
        $acc = $this->accounts['c:'.$key] ?? $this->accounts['n:'.$key] ?? null;
        if ($acc === null) {
            $r->error("Account \"{$row['account']}\" is not in the chart of accounts.");
        } elseif ($acc['is_group']) {
            $r->error("Account \"{$row['account']}\" is a group heading: post to one of its sub-accounts.");
        } elseif (! $acc['is_active']) {
            $r->error("Account \"{$row['account']}\" is inactive.");
        }

        $debit = self::amount($row['debit'] ?? null);
        $credit = self::amount($row['credit'] ?? null);
        if ($debit === null || $credit === null) {
            $r->error('Debit and credit must be plain positive numbers (no currency signs; 2 decimals at most).');
        } elseif (($debit > 0) === ($credit > 0)) {
            $r->error($debit > 0 ? 'A line is either a debit or a credit, not both.' : 'The line has neither a debit nor a credit.');
        }

        $party = null;
        if (($row['party'] ?? null) !== null || ($row['party_type'] ?? null) !== null) {
            if (($row['party'] ?? null) === null || ($row['party_type'] ?? null) === null) {
                $r->error('Party type and party must be given together.');
            } else {
                [$party, $why] = $this->resolveParty(mb_strtolower($row['party_type']), (string) $row['party'], $ctx);
                if ($party === null) {
                    $r->error($why);
                }
            }
        }

        $r->data = ['account_id' => $acc['id'] ?? null, 'debit' => $debit ?? 0, 'credit' => $credit ?? 0, 'party_type' => $party['type'] ?? null, 'party_entity_id' => $party['id'] ?? null, 'description' => $row['description'] ?? null];
        $r->summary = ($row['account'] ?? '?').' · '.Money::fmt(($debit ?? 0) > 0 ? $debit : ($credit ?? 0)).(($debit ?? 0) > 0 ? ' Dr' : ' Cr').(isset($row['party']) ? ' · '.$row['party'] : '');

        return $r;
    }

    /** @return array{0: ?array{type: string, id: string}, 1: string} */
    private function resolveParty(string $type, string $ref, ImportContext $ctx): array
    {
        $co = $ctx->companyId;
        $find = match ($type) {
            'patient' => fn () => Patient::query()->where('company_id', $co)->where('mrn', $ref)->value('id')
                ?? DB::table('import_external_ids')->where('company_id', $co)->where('entity', 'patient')->where('external_id', $ref)->value('entity_id'),
            'corporate' => fn () => DB::table('corporate_clients')->where('company_id', $co)->whereRaw('lower(code) = ?', [mb_strtolower($ref)])->whereNull('deleted_at')->value('id'),
            'supplier' => fn () => DB::table('suppliers')->where('company_id', $co)->whereRaw('lower(code) = ?', [mb_strtolower($ref)])->whereNull('deleted_at')->value('id'),
            'referrer' => fn () => DB::table('referrers')->where('company_id', $co)->whereRaw('lower(code) = ?', [mb_strtolower($ref)])->whereNull('deleted_at')->value('id')
                ?? DB::table('import_external_ids')->where('company_id', $co)->where('entity', 'referrer')->where('external_id', $ref)->value('entity_id'),
            'insurer' => fn () => DB::table('insurers')->where('company_id', $co)->whereRaw('lower(code) = ?', [mb_strtolower($ref)])->whereNull('deleted_at')->value('id'),
            default => null,
        };
        if ($find === null) {
            return [null, "Party type \"{$type}\" is not patient, corporate, insurer, supplier or referrer."];
        }
        $id = $find();

        return $id === null ? [null, "No {$type} \"{$ref}\" in this company."] : [['type' => $type, 'id' => (string) $id], ''];
    }

    public function commit(RowResult $row, ImportContext $ctx): string
    {
        return $row->externalId ?? '';  // lines are posted together in finish()
    }

    public function finish(array $rows, ImportContext $ctx): array
    {
        $new = array_values(array_filter($rows, fn (RowResult $r) => $r->isNew()));
        if ($new === []) {
            return [];
        }

        $debit = array_sum(array_map(fn ($r) => $r->data['debit'], $new));
        $credit = array_sum(array_map(fn ($r) => $r->data['credit'], $new));
        $extra = ['debit_total' => Money::fmt($debit), 'credit_total' => Money::fmt($credit), 'balanced' => $debit === $credit];

        $date = (string) ($ctx->options['go_live_date'] ?? '');
        if (BaseKind::date($date) !== $date || $date > now()->toDateString()) {
            $extra['blocking_errors'][] = 'Give the go-live date as YYYY-MM-DD (today or earlier).';
        }
        if ($debit !== $credit) {
            $extra['blocking_errors'][] = 'The opening balances do not balance: debits '.Money::fmt($debit).' and credits '.Money::fmt($credit).' differ by '.Money::fmt(abs($debit - $credit)).'. Add the balancing line (for example opening balance equity). Nothing was posted.';
        }
        if (isset($extra['blocking_errors']) || $ctx->dryRun) {
            return $extra;
        }

        $parties = app(PartyService::class);
        $lines = array_map(fn (RowResult $r) => array_filter([
            'account_id' => $r->data['account_id'], 'debit' => Money::fmt($r->data['debit']), 'credit' => Money::fmt($r->data['credit']), 'description' => $r->data['description'],
            'party_id' => $r->data['party_type'] === null ? null : $parties->forEntity($ctx->companyId, $r->data['party_type'], $r->data['party_entity_id']),
        ], fn ($v) => $v !== null), $new);

        try {
            $entry = app(JournalService::class)->record(['branch_id' => $ctx->branchId, 'entry_date' => $date, 'voucher_type' => 'JV', 'entry_kind' => 'opening',
                'description' => 'Opening balances at go-live (imported)', 'reference' => 'OPENING'], $lines, $ctx->user);
        } catch (AccountingException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }

        return $extra + ['journal_entry_id' => $entry->id, 'voucher_number' => $entry->voucher_number, 'lines' => count($lines)];
    }
}
