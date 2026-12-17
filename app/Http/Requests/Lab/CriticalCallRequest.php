<?php

namespace App\Http\Requests\Lab;

class CriticalCallRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'called_to' => ['required', 'string', 'max:150'], 'role' => ['required', 'in:physician,nurse,patient,relative,other'], 'read_back' => ['required', 'accepted'],
            'contact' => ['nullable', 'string', 'max:60'], 'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
