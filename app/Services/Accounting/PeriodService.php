<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Accounting\PeriodRequest;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Accounting periods: monthly by default, created on first use; open -> closed (reopenable) -> locked (forever). */
class PeriodService
{
    public function __construct(private readonly PeriodRequestService $requests) {}

    /** Why nothing can be posted in $period, and what to do about it. */
    public static function closedMessage(object $period): string
    {
        return "The accounting period {$period->name} is {$period->status}: nothing can be posted in it."
            .($period->status === 'closed' ? ' The main accountant can open it: Books > Periods.' : ' Post it in the current month instead.');
    }

    /** Today's date in the company's time zone (the lab's business day, not UTC). */
    public function today(string $companyId): string
    {
        return Carbon::now((string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: config('app.timezone')))->toDateString();
    }

    /** The period that contains $date, created as a calendar month when none exists yet. */
    public function ensure(string $companyId, CarbonInterface $date): object
    {
        $day = $date->toDateString();
        $row = DB::table('accounting_periods')->where('company_id', $companyId)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->first();

        if ($row !== null) {
            return $row;
        }

        // two requests creating the first period of a month at once would trip the overlap guard: serialise per company
        return DB::transaction(function () use ($companyId, $date, $day) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 11))', ['accounting-period:'.$companyId]);

            $row = DB::table('accounting_periods')->where('company_id', $companyId)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->first();
            if ($row !== null) {
                return $row;
            }

            $start = $date->copy()->startOfMonth();
            DB::table('accounting_periods')->insert([
                'id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'name' => $start->format('Y-m'), 'starts_on' => $start->toDateString(),
                'ends_on' => $date->copy()->endOfMonth()->toDateString(), 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('accounting_periods')->where('company_id', $companyId)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->first();
        });
    }

    /** Close: no more postings. Refused while draft entries are still waiting in the period. */
    public function close(AccountingPeriod $period, User $by): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $by) {
            $period = AccountingPeriod::query()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            if ($period->status !== 'open') {
                throw new AccountingException("Period {$period->name} is already {$period->status}.", 'period_not_open', 409);
            }
            $drafts = DB::table('accounting_journal_entries')->where('company_id', $period->company_id)->where('accounting_period_id', $period->id)->where('status', 'draft')->count();
            if ($drafts > 0) {
                throw new AccountingException("Period {$period->name} still has {$drafts} draft entries: post or delete them first.", 'period_has_drafts', 409, ['drafts' => $drafts]);
            }

            $period->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->getKey()])->save();

            return $period;
        });
    }

    /** Open a closed period again. Branches that asked for it are answered by this. */
    public function reopen(AccountingPeriod $period, User $by): AccountingPeriod
    {
        [$period, $answered] = DB::transaction(function () use ($period, $by) {
            $period = AccountingPeriod::query()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            if ($period->status === 'locked') {
                throw new AccountingException("Period {$period->name} is locked and can never be reopened.", 'period_locked', 409);
            }
            if ($period->status === 'open') {
                return [$period, collect()];
            }

            $period->forceFill(['status' => 'open', 'closed_at' => null, 'closed_by' => null])->save();

            return [$period, $this->requests->settleOpened($period, $by)];
        });
        $answered->each(fn (PeriodRequest $r) => $this->requests->tellRequester($r));

        return $period;
    }

    /** Lock: a closed period becomes permanent (year-end). */
    public function lock(AccountingPeriod $period, User $by): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $by) {
            $period = AccountingPeriod::query()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            if ($period->status !== 'closed') {
                throw new AccountingException('Close the period before locking it.', 'period_not_closed', 409);
            }

            if (PeriodRequest::query()->where('accounting_period_id', $period->id)->where('status', 'pending')->exists()) {
                throw new AccountingException("A branch is waiting for {$period->name} to be opened: answer its request before locking.", 'period_has_requests', 409);
            }

            $period->forceFill(['status' => 'locked', 'locked_at' => now(), 'locked_by' => $by->getKey()])->save();

            return $period;
        });
    }
}
