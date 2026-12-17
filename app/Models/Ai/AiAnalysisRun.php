<?php

namespace App\Models\Ai;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\Ai\AiAnalysisRunFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One provider/model call chain for an analysis. raw_output is encrypted and never audited or returned by the API. */
class AiAnalysisRun extends Model
{
    /** @use HasFactory<AiAnalysisRunFactory> */
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'ai_analysis_runs';

    protected $guarded = ['id', 'company_id'];

    protected array $auditExclude = ['raw_output'];

    protected function casts(): array
    {
        return [
            'raw_output' => 'encrypted',
            'parsed_ok' => 'boolean', 'repaired' => 'boolean', 'refused' => 'boolean',
            'cost_estimate' => 'decimal:6',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function analysis(): BelongsTo
    {
        return $this->belongsTo(AiAnalysis::class, 'analysis_id');
    }
}
