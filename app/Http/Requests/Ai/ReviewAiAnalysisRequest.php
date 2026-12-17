<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;
use Illuminate\Validation\Rule;

class ReviewAiAnalysisRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['accepted', 'edited', 'rejected'])],
            'edited_text' => ['required_if:decision,edited', 'nullable', 'string', 'max:4000'],
            'edited_text_ur' => ['nullable', 'string', 'max:8000'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
