<?php

namespace App\Http\Requests\Lab;

class SampleRejectRequest extends LabRequest
{
    public function rules(): array
    {
        return ['rejection_reason_id' => ['required', 'uuid'], 'note' => ['nullable', 'string', 'max:255']];
    }
}
