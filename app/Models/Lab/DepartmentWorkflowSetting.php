<?php

namespace App\Models\Lab;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DepartmentWorkflowSetting extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'department_workflow_settings';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'requires_verification' => 'boolean',
            'allow_self_verification' => 'boolean',
            'critical_call_required' => 'boolean',
            'release_requires_payment' => 'boolean',
            'auto_verify_enabled' => 'boolean',
            'auto_verify_rules' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
}
