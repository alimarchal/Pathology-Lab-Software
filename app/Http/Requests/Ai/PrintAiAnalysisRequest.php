<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;
use App\Services\Reports\ReportEngine;
use Illuminate\Validation\Rule;

class PrintAiAnalysisRequest extends LabRequest
{
    public function rules(): array
    {
        return ['print' => ['required', 'boolean'], 'language' => ['sometimes', 'nullable', Rule::in(ReportEngine::AI_LANGUAGES)]];
    }
}
