<?php

namespace App\Models\Catalog;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\Department;
use App\Models\Platform\BrandingProfile;
use App\Models\Result\Report;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReportTemplate extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'report_templates';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'layout' => 'array',
            'show_logo' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'report_template_id');
    }

    public function printNotes(): HasMany
    {
        return $this->hasMany(PrintNote::class, 'report_template_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'report_template_id');
    }

    public function brandingProfile(): BelongsTo
    {
        return $this->belongsTo(BrandingProfile::class, 'branding_profile_id');
    }
}
