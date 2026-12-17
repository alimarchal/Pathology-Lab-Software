<?php

namespace App\Models\Platform;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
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
}
