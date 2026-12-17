<?php

namespace App\Models\Lab;

use App\Models\Catalog\ReportTemplate;
use App\Models\Catalog\Test;
use App\Models\Catalog\TestCategory;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use App\Models\Party\ReferrerCommissionRule;
use Database\Factories\Lab\DepartmentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'departments';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function testCategories(): HasMany
    {
        return $this->hasMany(TestCategory::class, 'department_id');
    }

    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'department_id');
    }

    public function reportTemplates(): HasMany
    {
        return $this->hasMany(ReportTemplate::class, 'department_id');
    }

    public function referrerCommissionRules(): HasMany
    {
        return $this->hasMany(ReferrerCommissionRule::class, 'department_id');
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(Instrument::class, 'department_id');
    }
}
