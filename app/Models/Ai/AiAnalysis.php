<?php

namespace App\Models\Ai;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\User;
use Database\Factories\Ai\AiAnalysisFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One AI analysis request. Decision support only: nothing in here is ever written back to results, flags or statuses. */
class AiAnalysis extends Model
{
    /** @use HasFactory<AiAnalysisFactory> */
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'ai_analyses';

    protected $guarded = ['id', 'company_id'];

    /** The payload is huge and already stored encrypted; the encrypted/clinical text columns are masked in the audit log. */
    protected array $auditExclude = ['payload'];

    protected array $auditMask = ['summary_en', 'summary_ur', 'doctor_note_en', 'doctor_note_ur', 'urgency_text', 'interpretations', 'also_consider', 'could_be_wrong', 'reviewed_text', 'reviewed_text_ur', 'patient_summary'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'consent_snapshot' => 'array',
            'providers' => 'array',
            'followup_tests' => 'array',
            'confidence_breakdown' => 'array',
            'confidence_score' => 'decimal:3',
            'cost_estimate' => 'decimal:6',
            'models_disagree' => 'boolean',
            'printed_on_report' => 'boolean',
            'summary_en' => 'encrypted',
            'summary_ur' => 'encrypted',
            'doctor_note_en' => 'encrypted',
            'doctor_note_ur' => 'encrypted',
            'urgency_text' => 'encrypted:array',
            'interpretations' => 'encrypted:array',
            'also_consider' => 'encrypted:array',
            'could_be_wrong' => 'encrypted:array',
            'reviewed_text' => 'encrypted',
            'reviewed_text_ur' => 'encrypted',
            'patient_summary' => 'encrypted',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'patient_summary_approved_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiAnalysisRun::class, 'analysis_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(AiAnalysisFinding::class, 'analysis_id')->orderBy('sort_order');
    }

    public function isReviewedForUse(): bool
    {
        return in_array($this->review_decision, ['accepted', 'edited'], true);
    }
}
