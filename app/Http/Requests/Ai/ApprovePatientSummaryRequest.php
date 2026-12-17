<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;

class ApprovePatientSummaryRequest extends LabRequest
{
    public function rules(): array
    {
        return ['text' => ['nullable', 'string', 'max:2500']];
    }
}
