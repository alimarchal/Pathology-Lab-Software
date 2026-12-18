<?php

namespace App\Http\Requests\Lab;

/** Switch one parameter of one order line off ("not performed", reason required) or back on. */
class NotPerformedRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'not_performed' => ['required', 'boolean'],
            'reason' => ['required_if:not_performed,true,1', 'nullable', 'string', 'max:200'],
        ];
    }
}
