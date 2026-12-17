<?php

namespace App\Http\Requests\Lab;

class ApprovalOpenRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:discount,waiver,refund'], 'subject_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:3', 'max:500'],
            'payload' => ['required', 'array'],
            'payload.mode' => ['required_if:kind,discount', 'in:percent,amount'], 'payload.value' => ['required_if:kind,discount', 'numeric', 'gt:0'],
            'payload.category' => ['required_if:kind,waiver', 'in:charity,staff,owner,other'], 'payload.amount' => ['required_if:kind,waiver,refund', 'numeric', 'gt:0'],
            'payload.method' => ['required_if:kind,refund', 'in:cash,card,bank_transfer,cheque,wallet,online'],
        ];
    }
}
