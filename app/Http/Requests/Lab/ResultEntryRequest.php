<?php

namespace App\Http\Requests\Lab;

class ResultEntryRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'mode' => ['nullable', 'in:enter,draft'],
            'entries' => ['required', 'array', 'min:1', 'max:500'],
            'entries.*.order_item_id' => ['required', 'uuid'], 'entries.*.parameter_id' => ['required', 'uuid'],
            'entries.*.value' => ['nullable', 'string', 'max:2000'], 'entries.*.remarks' => ['nullable', 'string', 'max:500'],
        ];
    }
}
