<?php

namespace App\Services\Access;

use App\Models\Branch;
use App\Models\Platform\BrandingProfile;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Company admin opens / edits / closes branches within the plan limits and decides who works there. */
class BranchService
{
    public function __construct(private readonly PlanLimits $limits, private readonly AccessAudit $audit, private readonly CurrentTenant $tenant) {}

    public function find(string $id): Branch
    {
        return Branch::query()->whereKey($id)->firstOrFail();
    }

    /** @param  array<string, mixed>  $data  code, name, phone, email, address, city, numbering_prefix, price_list_id */
    public function create(array $data): Branch
    {
        $companyId = (string) $this->tenant->companyId();

        return DB::transaction(function () use ($data, $companyId) {
            $this->limits->assertCanAddBranch($companyId);
            $branch = new Branch($this->fields($data));
            $branch->forceFill(['is_active' => true, 'is_main' => false])->save();
            $this->audit->log('branch_created', 'branch', $branch->id, null, ['code' => $branch->code, 'name' => $branch->name]);

            return $branch;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Branch $branch, array $data): Branch
    {
        return DB::transaction(function () use ($branch, $data) {
            $branch->fill($this->fields($data))->save();
            $this->audit->log('branch_updated', 'branch', $branch->id, null, ['fields' => array_keys($data)]);

            return $branch;
        });
    }

    public function close(Branch $branch): Branch
    {
        if ($branch->is_main) {
            throw ValidationException::withMessages(['branch' => 'The head-office branch cannot be closed.']);
        }

        // a closed branch is unreachable for its staff: an open cashier shift would be stuck with its cash unreconciled
        $open = DB::table('cashier_shifts')->where('company_id', $branch->company_id)->where('branch_id', $branch->id)->where('status', 'open')->count();

        if ($open > 0) {
            throw ValidationException::withMessages(['branch' => "Close the {$open} open cashier shift(s) of this branch before closing it."]);
        }

        return DB::transaction(function () use ($branch) {
            $branch->forceFill(['is_active' => false, 'closed_at' => now()])->save();

            // staff whose default branch closed fall back to their first remaining branch (or none)
            $fallback = fn (string $userId) => DB::table('branch_user as bu')->forCompany()->join('branches as b', 'b.id', '=', 'bu.branch_id')
                ->where('bu.user_id', $userId)->where('b.is_active', true)->where('b.id', '!=', $branch->id)->orderByDesc('b.is_main')->value('b.id');

            foreach (DB::table('users')->where('company_id', $branch->company_id)->where('default_branch_id', $branch->id)->pluck('id') as $userId) {
                DB::table('users')->forCompany()->where('id', $userId)->update(['default_branch_id' => $fallback($userId)]);
            }

            $this->audit->log('branch_closed', 'branch', $branch->id);

            return $branch;
        });
    }

    public function reopen(Branch $branch): Branch
    {
        return DB::transaction(function () use ($branch) {
            $this->limits->assertCanAddBranch((string) $branch->company_id);
            $branch->forceFill(['is_active' => true, 'closed_at' => null])->save();
            $this->audit->log('branch_reopened', 'branch', $branch->id);

            return $branch;
        });
    }

    /**
     * Who may work in this branch (replaces the staff list of that branch).
     *
     * @param  list<string>  $userIds
     */
    public function syncStaff(Branch $branch, array $userIds): Branch
    {
        $companyId = (string) $branch->company_id;
        $ids = array_values(array_unique($userIds));
        $found = DB::table('users')->where('company_id', $companyId)->where('account_type', 'staff')->whereNull('deleted_at')->whereIn('id', $ids)->pluck('id')->all();

        if (count($found) !== count($ids)) {
            throw ValidationException::withMessages(['user_ids' => 'One or more users do not exist in this company.']);
        }

        return DB::transaction(function () use ($branch, $ids, $companyId) {
            $branch->users()->sync(collect($ids)->mapWithKeys(fn ($id) => [$id => ['company_id' => $companyId]])->all());
            $this->audit->log('branch_staff_set', 'branch', $branch->id, null, ['users' => count($ids)]);

            return $branch;
        });
    }

    /** Create the branch's own branding override as a copy of the company profile (edit it in the branding screens afterwards). */
    public function createBrandingOverride(Branch $branch, User $actor): BrandingProfile
    {
        $existing = BrandingProfile::allBranches()->where('branch_id', $branch->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(fn () => $this->tenant->runAs((string) $branch->company_id, $branch->id, function () use ($branch) {
            $base = BrandingProfile::allBranches()->whereNull('branch_id')->first();
            $profile = $base?->replicate() ?? new BrandingProfile(['name' => $branch->name]);
            $profile->forceFill(['company_id' => $branch->company_id, 'branch_id' => $branch->id, 'name' => $branch->name.' (branch)'])->save();
            $this->audit->log('branch_branding_override_created', 'branch', $branch->id, null, ['branding_profile_id' => $profile->id]);

            return $profile;
        }));
    }

    /** @return array<string, mixed> */
    private function fields(array $data): array
    {
        $out = array_intersect_key($data, array_flip(['code', 'name', 'phone', 'email', 'address', 'city', 'numbering_prefix', 'price_list_id']));

        if (isset($out['code'])) {
            $out['code'] = strtoupper($out['code']);
        }

        if (isset($out['numbering_prefix'])) {
            $out['numbering_prefix'] = strtoupper($out['numbering_prefix']);
        }

        return $out;
    }
}
