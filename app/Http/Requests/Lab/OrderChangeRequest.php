<?php

namespace App\Http\Requests\Lab;

class OrderChangeRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'priority' => ['sometimes', 'in:routine,urgent,stat'], 'clinical_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'referrer_id' => ['sometimes', 'nullable', 'uuid'], 'collection_centre_id' => ['sometimes', 'nullable', 'uuid'],
            'items' => ['sometimes', 'array', 'min:1', 'max:200'], 'items.*.type' => ['required_with:items', 'in:test,package'], 'items.*.id' => ['required_with:items', 'uuid'], 'items.*.price' => ['nullable', 'numeric', 'gt:0', 'max:99999999'], 'items.*.save_as_price' => ['nullable', 'boolean'],
        ];
    }
}
