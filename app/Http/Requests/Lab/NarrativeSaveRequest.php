<?php

namespace App\Http\Requests\Lab;

class NarrativeSaveRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'sections' => ['nullable', 'array', 'max:100'], 'sections.*' => ['nullable', 'string', 'max:20000'],
            'impression' => ['nullable', 'string', 'max:10000'], 'recommendation' => ['nullable', 'string', 'max:5000'], 'is_critical' => ['boolean'],
            'reason' => [$this->routeIs('lab.narrative.amend') ? 'required' : 'nullable', 'string', 'min:5', 'max:500'],
        ];
    }
}
