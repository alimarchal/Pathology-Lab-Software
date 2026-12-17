<?php

namespace App\Models\Lab;

use App\Models\Catalog\TestParameter;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\Lab\UnitFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'units';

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

    public function testParameters(): HasMany
    {
        return $this->hasMany(TestParameter::class, 'unit_id');
    }
}
