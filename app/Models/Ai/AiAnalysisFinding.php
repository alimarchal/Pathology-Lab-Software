<?php

namespace App\Models\Ai;

use App\Models\Catalog\TestParameter;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\Ai\AiAnalysisFindingFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiAnalysisFinding extends Model
{
    /** @use HasFactory<AiAnalysisFindingFactory> */
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'ai_analysis_findings';

    protected $guarded = ['id', 'company_id'];

    protected array $auditMask = ['finding_text', 'finding_text_ur', 'evidence'];

    protected function casts(): array
    {
        return [
            'finding_text' => 'encrypted', 'finding_text_ur' => 'encrypted', 'evidence' => 'encrypted',
            'agreement' => 'decimal:3', 'model_certainty' => 'decimal:3', 'confidence' => 'decimal:3',
            'confidence_breakdown' => 'array', 'followup_codes' => 'array', 'models_disagree' => 'boolean',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function analysis(): BelongsTo
    {
        return $this->belongsTo(AiAnalysis::class, 'analysis_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parameter_id');
    }
}
