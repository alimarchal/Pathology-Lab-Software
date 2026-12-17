<?php

namespace App\Services\Accounting\Posting;

use App\Exceptions\AccountingException;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\PartyService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** One kind of source document (invoice, payment ...). Knows how to turn the document into the lines the ledger should hold. */
abstract class SourcePoster
{
    /** @var array<string, string> */
    private array $timezones = [];

    public function __construct(protected readonly AccountRoles $roles, protected readonly PartyService $parties) {}

    /** Source type stored on the journal entries (accounting_journal_entries.source_type). */
    abstract public function type(): string;

    /**
     * The desired ledger state of the source, or null when it is not ready/does not exist (nothing is posted, existing entries stay).
     *
     * @param  bool  $posted  true when the ledger already holds entries of this source
     */
    abstract public function state(string $companyId, string $id, bool $posted): ?SourceState;

    /** Account for the money side of a payment method at a branch (cash drawer, bank, card clearing, wallet). */
    protected function moneyAccount(string $companyId, string $method, string $branchId, ?string $bankAccountId = null): string
    {
        if ($bankAccountId !== null) {
            return (string) DB::table('accounting_bank_accounts')->where('company_id', $companyId)->where('id', $bankAccountId)->value('account_id')
                ?: throw new AccountingException('Unknown bank account.', 'bank_account', 422);
        }

        return match ($method) {
            'cash' => $this->roles->accountId($companyId, 'cash', $branchId),
            'card' => $this->roles->accountId($companyId, 'card_clearing'),
            'wallet' => $this->roles->accountId($companyId, 'wallet'),
            default => $this->roles->accountId($companyId, 'bank'),
        };
    }

    /** Local (company time zone) calendar date of a stored timestamp. */
    protected function day(string $companyId, mixed $timestamp): string
    {
        return Carbon::parse($timestamp)->setTimezone($this->timezone($companyId))->toDateString();
    }

    public function today(string $companyId): string
    {
        return Carbon::now($this->timezone($companyId))->toDateString();
    }

    protected function timezone(string $companyId): string
    {
        return $this->timezones[$companyId] ??= (string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: config('app.timezone'));
    }

    /** Receivable account + party of an invoice/payment payer. @return array{0: string, 1: string} [account id, party id] */
    protected function receivable(string $companyId, ?string $corporateId, ?string $patientId): array
    {
        if ($corporateId !== null) {
            return [$this->roles->accountId($companyId, 'ar_corporate'), $this->parties->forEntity($companyId, 'corporate', $corporateId)];
        }

        return [$this->roles->accountId($companyId, 'ar'), $this->parties->forEntity($companyId, 'patient', (string) $patientId)];
    }

    protected function cents(mixed $amount): int
    {
        return (int) round(((float) ($amount ?? 0)) * 100);
    }

    protected function at(CarbonInterface|string $date): string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : (string) $date;
    }
}
