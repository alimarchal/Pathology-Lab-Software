<?php

namespace App\Models\Lab;

use App\Models\Catalog\Test;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Sample;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Container extends Model
{
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'containers';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'volume_ml' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'container_id');
    }

    public function samples(): HasMany
    {
        return $this->hasMany(Sample::class, 'container_id');
    }
}
