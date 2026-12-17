<?php

namespace App\Http\Requests\Accounting;

use Illuminate\Foundation\Http\FormRequest;

class ReconcileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('accounting.banks_manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'statement_date' => ['required', 'date_format:Y-m-d'],
            'statement_balance' => ['required', 'numeric', 'between:-9999999999999,9999999999999'],
            'line_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'line_ids.*' => ['uuid', 'distinct'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
