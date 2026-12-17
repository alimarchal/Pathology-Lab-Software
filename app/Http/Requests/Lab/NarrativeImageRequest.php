<?php

namespace App\Http\Requests\Lab;

class NarrativeImageRequest extends LabRequest
{
    public function rules(): array
    {
        return ['image' => ['required', 'file', 'max:15360'], 'caption' => ['nullable', 'string', 'max:255']];
    }
}
