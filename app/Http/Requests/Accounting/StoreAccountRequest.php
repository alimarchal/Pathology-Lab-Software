<?php

namespace App\Http\Requests\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('accounting.chart_manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);

        return [
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-\.]+$/', Rule::unique('accounting_chart_of_accounts', 'code')->where('company_id', $company)],
            'name' => ['required', 'string', 'max:150'],
            'name_ur' => ['nullable', 'string', 'max:150'],
            'parent_id' => ['required', 'uuid', $own('accounting_chart_of_accounts')],
            'is_group' => ['sometimes', 'boolean'],
            'is_contra' => ['sometimes', 'boolean'],
            'section' => ['nullable', Rule::in(['current_asset', 'noncurrent_asset', 'current_liability', 'noncurrent_liability', 'equity', 'revenue', 'contra_revenue', 'other_income', 'cost_of_services', 'operating_expense', 'other_expense'])],
            'cash_flow' => ['nullable', Rule::in(['cash', 'operating', 'investing', 'financing'])],
            'branch_id' => ['nullable', 'uuid', $own('branches')],
            'department_id' => ['nullable', 'uuid', $own('departments')],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
