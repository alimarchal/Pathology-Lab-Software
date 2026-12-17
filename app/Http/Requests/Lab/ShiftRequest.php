<?php

namespace App\Http\Requests\Lab;

class ShiftRequest extends LabRequest
{
    public function rules(): array
    {
        return $this->routeIs('lab.shifts.open')
            ? ['opening_cash' => ['nullable', 'numeric', 'min:0', 'max:99999999']]
            : ['counted_cash' => ['required', 'numeric', 'min:0', 'max:99999999'], 'notes' => ['nullable', 'string', 'max:500']];
    }
}
