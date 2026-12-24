<?php

namespace App\Services\Lab;

use App\Events\Lab\NotificationPushed;
use App\Models\Platform\DatabaseNotification;
use App\Models\User;
use App\Notifications\LabNotification;
use App\Services\Access\EffectivePermissions;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sends stored notifications to the right people. Recipients are "everyone in this company who effectively holds a permission
 * (through a role or directly) and can work in the branch". Channel choice (in-app / e-mail) is each user's preference
 * (LabNotification::via); when config('lab.realtime') is on the same event is also pushed on the user's private channel.
 */
class LabNotifier
{
    public function __construct(private CurrentTenant $tenant) {}

    /** @param  list<string>  $exceptUserIds  e.g. the person who just did the work */
    public function toPermission(string $permission, LabNotification $notification, ?string $branchId = null, array $exceptUserIds = []): int
    {
        return $this->toUsers($this->usersWithPermission($permission, $branchId, $exceptUserIds), $notification);
    }

    /** @param  iterable<User>  $users */
    public function toUsers(iterable $users, LabNotification $notification): int
    {
        $users = collect($users)->unique(fn (User $u) => $u->getKey())->values();
        if ($users->isEmpty()) {
            return 0;
        }

        foreach ($users as $user) {
            $user->notify(clone $notification);
        }

        $this->push($users, $notification);

        return $users->count();
    }

    /**
     * Real-time adapter (Reverb / Pusher protocol). Off unless LAB_REALTIME=true; a broadcaster that is down or not installed must never
     * break the business step, the stored notification above is the source of truth and clients fall back to polling.
     *
     * @param  Collection<int, User>  $users
     */
    private function push(Collection $users, LabNotification $notification): void
    {
        if (! config('lab.realtime') || config('broadcasting.default') === null || config('broadcasting.default') === 'null') {
            return;
        }

        foreach ($users as $user) {
            try {
                event(new NotificationPushed((string) $user->company_id, $user->getKey(), $notification::event(), $notification->payload(), DatabaseNotification::unreadCountFor($user->getKey())));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** @return Collection<int, User> */
    public function usersWithPermission(string $permission, ?string $branchId = null, array $exceptUserIds = []): Collection
    {
        $company = $this->tenant->companyId();
        if ($company === null) {
            return collect();
        }

        // "whoever verifies may also approve": then the verifiers hear about results waiting for approval too
        $source = EffectivePermissions::DELEGATED[$permission] ?? null;
        $names = $source !== null && InsuranceSettings::stateFor($company)['verifier_approves'] ? [$permission, $source] : [$permission];

        $viaRole = DB::table('model_has_roles as mr')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'mr.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('mr.company_id', $company)->where('mr.model_type', (new User)->getMorphClass())->whereIn('p.name', $names)->select('mr.model_id');
        $direct = DB::table('model_has_permissions as mp')->join('permissions as p', 'p.id', '=', 'mp.permission_id')
            ->where('mp.company_id', $company)->where('mp.model_type', (new User)->getMorphClass())->whereIn('p.name', $names)->select('mp.model_id');

        return User::query()->where('company_id', $company)->where('is_active', true)->where('account_type', 'staff')
            ->where(fn ($q) => $q->whereIn('id', $viaRole)->orWhereIn('id', $direct))
            ->when($exceptUserIds !== [], fn ($q) => $q->whereNotIn('id', $exceptUserIds))
            ->when($branchId, fn ($q) => $q->where(fn ($w) => $w->where('default_branch_id', $branchId)
                ->orWhereIn('id', DB::table('branch_user')->forCompany()->where('branch_id', $branchId)->select('user_id'))
                ->orWhereIn('id', DB::table('model_has_roles as vr')->join('role_has_permissions as vrp', 'vrp.role_id', '=', 'vr.role_id')->join('permissions as vp', 'vp.id', '=', 'vrp.permission_id')->where('vr.company_id', $company)->where('vp.name', 'branches.view_all')->select('vr.model_id'))))
            ->get();
    }
}
