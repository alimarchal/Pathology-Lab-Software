<?php

namespace App\Models\Quality;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QcMaterial extends Model
{
    use BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'qc_materials';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function qcTargets(): HasMany
    {
        return $this->hasMany(QcTarget::class, 'material_id');
    }

    public function qcRuns(): HasMany
    {
        return $this->hasMany(QcRun::class, 'material_id');
    }
}
