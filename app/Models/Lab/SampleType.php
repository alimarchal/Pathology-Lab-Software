<?php

namespace App\Models\Lab;

use App\Models\Catalog\Test;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Sample;
use Database\Factories\Lab\SampleTypeFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SampleType extends Model
{
    /** @use HasFactory<SampleTypeFactory> */
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'sample_types';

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

    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'sample_type_id');
    }

    public function samples(): HasMany
    {
        return $this->hasMany(Sample::class, 'sample_type_id');
    }
}
