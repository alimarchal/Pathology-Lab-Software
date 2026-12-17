<?php

namespace App\Http\Requests\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('accounting.banks_manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);
        $create = $this->isMethod('POST');

        return [
            'account_id' => [$create ? 'required' : 'prohibited', 'uuid', $own('accounting_chart_of_accounts')],
            'kind' => [$create ? 'required' : 'prohibited', Rule::in(['bank', 'cash', 'card_clearing', 'wallet'])],
            'name' => [$create ? 'required' : 'sometimes', 'string', 'max:150'],
            'branch_id' => ['nullable', 'uuid', $own('branches')],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_no' => ['nullable', 'string', 'max:40'],
            'iban' => ['nullable', 'string', 'max:34'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
