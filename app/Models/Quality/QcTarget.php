<?php

namespace App\Models\Quality;

use App\Models\Catalog\TestParameter;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QcTarget extends Model
{
    use BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'qc_targets';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'mean' => 'decimal:6',
            'sd' => 'decimal:6',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'instrument_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(QcMaterial::class, 'material_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parameter_id');
    }
}
