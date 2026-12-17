<?php

namespace App\Http\Requests\Lab;

class SampleTransferRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'barcodes' => ['required', 'array', 'min:1', 'max:200'], 'barcodes.*' => ['required', 'string', 'max:40', 'distinct'],
            'to_branch_id' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:255'], 'courier' => ['nullable', 'string', 'max:120'],
            'temperature_note' => ['nullable', 'string', 'max:120'], 'send_now' => ['nullable', 'boolean'],
        ];
    }
}
