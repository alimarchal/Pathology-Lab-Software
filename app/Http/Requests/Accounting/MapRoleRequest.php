<?php

namespace App\Http\Requests\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MapRoleRequest extends FormRequest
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
            'role' => ['required', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'account_id' => ['required', 'uuid', $own('accounting_chart_of_accounts')],
            'branch_id' => ['nullable', 'uuid', $own('branches')],
            'department_id' => ['nullable', 'uuid', $own('departments')],
        ];
    }
}
