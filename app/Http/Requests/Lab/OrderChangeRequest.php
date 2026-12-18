<?php

namespace App\Http\Requests\Lab;

use App\Support\Access\OptionalOrderFields;
use Illuminate\Validation\Validator;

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

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            foreach (OptionalOrderFields::denied($this->user(), $this->all()) as $key) {
                $v->errors()->add($key, 'This option is not available to you.');
            }
        });
    }
}
