<?php

namespace App\Http\Requests\Lab;

class ConflictResolveRequest extends LabRequest
{
    public function rules(): array
    {
        return ['choice' => ['required', 'in:manual,machine'], 'note' => ['nullable', 'string', 'max:500']];
    }
}
