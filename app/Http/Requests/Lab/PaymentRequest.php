<?php

namespace App\Http\Requests\Lab;

use App\Services\Lab\PaymentService;
use Illuminate\Validation\Rule;

class PaymentRequest extends LabRequest
{
    public function rules(): array
    {
        return ['method' => ['required', Rule::in(PaymentService::METHODS)], 'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'reference' => ['nullable', 'string', 'max:80']];
    }
}
