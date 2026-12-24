<?php

namespace App\Models\Platform;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'settings';

    protected $guarded = ['id', 'company_id'];

    /** PHI/PII: the audit log records that these changed, never the values. */
    protected array $auditMask = ['value'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'value' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** Effective value of a setting: the current branch's override if there is one, else the company-wide value, else $default. */
    public static function lookup(string $key, mixed $default = null): mixed
    {
        $row = static::query()->where('key', $key)->orderByRaw('branch_id IS NULL')->first();

        return $row === null || $row->value === null ? $default : $row->value;
    }

    /**
     * Write a company-wide (or, with $branchId, branch) setting. Needs a tenant (or an explicit bypass with company_id known).
     * Always runs in exactly that scope: with a branch selected, BelongsToBranch would otherwise stamp it on a company-wide row, so the setting
     * reached one branch only and the second save collided with the first.
     */
    public static function put(string $group, string $key, mixed $value, ?string $branchId = null): static
    {
        $tenant = app(CurrentTenant::class);
        $company = $tenant->companyId();
        $write = fn (): static => static::query()->updateOrCreate(['key' => $key, 'branch_id' => $branchId], ['group' => $group, 'value' => $value]);

        return $company === null ? $write() : $tenant->runAs((string) $company, $branchId, $write);
    }

    /**
     * What referrer commission is calculated on. `net` (default) = the invoice line after discounts, coupons and waivers;
     * `gross` = the list price. referrer_commissions.basis_amount snapshots the amount used.
     */
    public static function commissionBasis(): string
    {
        $basis = static::lookup('commission.basis', 'net');

        return in_array($basis, ['net', 'gross'], true) ? $basis : 'net';
    }
}
