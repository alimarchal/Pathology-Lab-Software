<?php

namespace App\Http\Requests\Lab;

class ResultAmendRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'value' => ['required', 'string', 'max:2000'], 'reason' => ['required', 'string', 'min:5', 'max:500'],
            'critical_call' => ['nullable', 'array'], 'critical_call.called_to' => ['required_with:critical_call', 'string', 'max:150'],
            'critical_call.role' => ['required_with:critical_call', 'in:physician,nurse,patient,relative,other'], 'critical_call.read_back' => ['required_with:critical_call', 'boolean'],
            'critical_call.contact' => ['nullable', 'string', 'max:60'], 'critical_call.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
