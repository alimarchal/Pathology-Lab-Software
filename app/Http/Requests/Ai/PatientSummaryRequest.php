<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;
use Illuminate\Validation\Rule;

class PatientSummaryRequest extends LabRequest
{
    public function rules(): array
    {
        return ['language' => ['required', Rule::in(['en', 'ur'])]];
    }
}
