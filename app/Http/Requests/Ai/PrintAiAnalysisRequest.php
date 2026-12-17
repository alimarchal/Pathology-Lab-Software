<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;

class PrintAiAnalysisRequest extends LabRequest
{
    public function rules(): array
    {
        return ['print' => ['required', 'boolean']];
    }
}
