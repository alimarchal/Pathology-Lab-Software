<?php

namespace App\Models\Lab;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Sample;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class RejectionReason extends Model
{
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'rejection_reasons';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'requires_recollection' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function samples(): HasMany
    {
        return $this->hasMany(Sample::class, 'rejection_reason_id');
    }
}
