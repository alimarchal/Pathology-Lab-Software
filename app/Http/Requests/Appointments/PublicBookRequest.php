<?php

namespace App\Http\Requests\Appointments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Public booking form. `website` is the honeypot: real people never see or fill it. */
class PublicBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'], 'phone' => ['required', 'string', 'min:10', 'max:20'], 'sex' => ['required', 'in:male,female,other'], 'age_years' => ['required', 'integer', 'between:0,120'],
            'type' => ['required', Rule::in(['lab_visit', 'home_collection'])],
            'date' => ['required', 'date_format:Y-m-d'], 'slot_start' => ['required', 'date_format:H:i'], 'resource_id' => ['nullable', 'uuid'],
            'address' => ['nullable', 'string', 'max:300', 'required_if:type,home_collection'],
            'items' => ['nullable', 'array', 'max:20'], 'items.*.type' => ['required', 'in:test,package'], 'items.*.id' => ['required', 'uuid'],
            'website' => ['nullable', 'string', 'max:200'],
        ];
    }
}
