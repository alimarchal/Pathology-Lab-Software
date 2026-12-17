<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\Unit;
use App\Models\Quality\QcResult;
use App\Models\Quality\QcTarget;
use App\Models\Result\Result;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TestParameter extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'test_parameters';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'is_reportable' => 'boolean',
            'allow_default' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parent_id');
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class, 'test_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function testParameters(): HasMany
    {
        return $this->hasMany(TestParameter::class, 'parent_id');
    }

    public function parameterOptions(): HasMany
    {
        return $this->hasMany(ParameterOption::class, 'parameter_id');
    }

    public function referenceRanges(): HasMany
    {
        return $this->hasMany(ReferenceRange::class, 'parameter_id');
    }

    public function analyzerTestMaps(): HasMany
    {
        return $this->hasMany(AnalyzerTestMap::class, 'parameter_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class, 'parameter_id');
    }

    public function qcTargets(): HasMany
    {
        return $this->hasMany(QcTarget::class, 'parameter_id');
    }

    public function qcResults(): HasMany
    {
        return $this->hasMany(QcResult::class, 'parameter_id');
    }
}
