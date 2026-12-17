<?php

namespace App\Models\Catalog;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnalyzerTestMap extends Model
{
    use BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'analyzer_test_maps';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'multiplier' => 'decimal:6',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'instrument_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parameter_id');
    }
}
