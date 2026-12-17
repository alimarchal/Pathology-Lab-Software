<?php

namespace App\Http\Requests\Lab;

/** Anything that must carry a human reason (cancel order / line, reject approval, ...). */
class ReasonRequest extends LabRequest
{
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:3', 'max:500'], 'note' => ['nullable', 'string', 'max:500']];
    }
}
