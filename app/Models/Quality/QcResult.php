<?php

namespace App\Models\Quality;

use App\Models\Catalog\TestParameter;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QcResult extends Model
{
    use BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'qc_results';

    protected $guarded = ['id', 'z_score', 'company_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'value' => 'decimal:6',
            'target_mean' => 'decimal:6',
            'target_sd' => 'decimal:6',
            'z_score' => 'decimal:4',
        ];
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parameter_id');
    }

    public function qcRun(): BelongsTo
    {
        return $this->belongsTo(QcRun::class, 'qc_run_id');
    }
}
