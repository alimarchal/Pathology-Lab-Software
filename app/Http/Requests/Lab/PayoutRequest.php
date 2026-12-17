<?php

namespace App\Http\Requests\Lab;

class PayoutRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'referrer_id' => ['required', 'uuid'], 'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'],
            'method' => ['required', 'in:cash,bank_transfer,cheque,wallet'], 'reference' => ['nullable', 'string', 'max:80'], 'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
