<?php

namespace App\Http\Requests\Lab;

class WaiveRequest extends LabRequest
{
    public function rules(): array
    {
        return ['category' => ['required', 'in:charity,staff,owner,other'], 'amount' => ['required', 'numeric', 'gt:0'], 'reason' => ['required', 'string', 'min:3', 'max:500']];
    }
}
