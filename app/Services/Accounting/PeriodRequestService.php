<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Accounting\PeriodRequest;
use App\Models\User;
use App\Notifications\PeriodRequestDecided;
use App\Notifications\PeriodRequested;
use App\Services\Lab\LabNotifier;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Late entries in a closed month: a branch asks, the main accountant opens the month (PeriodService::reopen) or declines with a reason. */
class PeriodRequestService
{
    public function __construct(private readonly CurrentTenant $tenant, private readonly LabNotifier $notifier) {}

    public function ask(AccountingPeriod $period, string $reason, User $by): PeriodRequest
    {
        $branchId = $this->tenant->branchId() ?? ($this->tenant->accessibleBranchIds($by)[0] ?? null);
        if ($branchId === null || ! in_array($branchId, $this->tenant->accessibleBranchIds($by), true)) {
            throw new AccountingException('You do not have access to this branch.', 'branch_forbidden', 403);
        }

        $request = DB::transaction(function () use ($period, $reason, $by, $branchId) {
            $period = AccountingPeriod::query()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            if ($period->status === 'open') {
                throw new AccountingException("Period {$period->name} is open: you can post the entry now.", 'period_open', 409);
            }
            if ($period->status === 'locked') {
                throw new AccountingException("Period {$period->name} is locked for good. Post the entry in the current month and name the old date in its description.", 'period_locked', 409);
            }
            if (PeriodRequest::query()->where('accounting_period_id', $period->id)->where('branch_id', $branchId)->where('status', 'pending')->exists()) {
                throw new AccountingException("Your branch has already asked for {$period->name}. The main accountant has not answered yet.", 'already_asked', 409);
            }

            return PeriodRequest::query()->create(['accounting_period_id' => $period->id, 'branch_id' => $branchId, 'reason' => $reason, 'requested_by' => $by->getKey()])->refresh();
        });

        $this->tell(fn () => $this->notifier->usersWithPermission('accounting.periods_manage', null, [$by->getKey()])->filter(fn (User $u) => ReportScope::worksInEveryBranch($this->tenant, $u)),
            fn () => new PeriodRequested((string) $request->id, (string) $request->period->name, (string) $request->branch->name));

        return $request;
    }

    public function decline(PeriodRequest $request, string $note, User $by): PeriodRequest
    {
        $request = DB::transaction(function () use ($request, $note, $by) {
            $request = PeriodRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            if ($request->status !== 'pending') {
                throw new AccountingException('This request was already answered.', 'already_answered', 409);
            }
            $request->forceFill(['status' => 'declined', 'decided_by' => $by->getKey(), 'decided_at' => now(), 'decision_note' => $note])->save();

            return $request;
        });
        $this->tellRequester($request);

        return $request;
    }

    /** The month was opened: that is the answer to everyone who was waiting. Call inside the transaction that opens it. @return Collection<int, PeriodRequest> */
    public function settleOpened(AccountingPeriod $period, User $by): Collection
    {
        return PeriodRequest::query()->where('accounting_period_id', $period->getKey())->where('status', 'pending')->orderBy('id')->lockForUpdate()->get()
            ->each(fn (PeriodRequest $r) => $r->forceFill(['status' => 'opened', 'decided_by' => $by->getKey(), 'decided_at' => now()])->save());
    }

    public function tellRequester(PeriodRequest $request): void
    {
        $this->tell(fn () => User::query()->whereKey($request->requested_by)->where('is_active', true)->get(),
            fn () => new PeriodRequestDecided((string) $request->id, (string) $request->period->name, (string) $request->status));
    }

    /** A notification problem never undoes the step it reports. */
    private function tell(\Closure $users, \Closure $make): void
    {
        try {
            $this->notifier->toUsers($users(), $make());
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
