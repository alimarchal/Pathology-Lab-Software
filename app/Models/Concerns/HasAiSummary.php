<?php

namespace App\Models\Concerns;

use App\Services\Ai\AiAnalysisPresenter;

/**
 * Read-only hook for the report renderer (see docs/ai-analysis.md): `$order->ai_summary` is the accepted/edited AI analysis that a doctor
 * switched on for printing, or null. It always carries the fixed bilingual warning that must print with it. `$order->ai_patient_summary`
 * is the doctor-approved plain-language text for the patient (null until approved). Neither accessor writes anything.
 */
trait HasAiSummary
{
    public function getAiSummaryAttribute(): ?array
    {
        return app(AiAnalysisPresenter::class)->printable($this);
    }

    public function getAiPatientSummaryAttribute(): ?array
    {
        return app(AiAnalysisPresenter::class)->patientSummary($this);
    }
}
