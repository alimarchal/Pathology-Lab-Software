<?php

namespace App\Http\Requests\Finance;

use App\Services\Accounting\FinanceService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Shape of one Money in / Money out entry. What the person may do (permission per kind, branch, dates) is judged by FinanceService::plan. */
class FinanceEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);

        return [
            'kind' => ['required', Rule::in(array_keys(FinanceService::KINDS))],
            'branch_id' => ['nullable', 'uuid'],
            'category' => ['nullable', 'string', 'max:30'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'entry_date' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['required', Rule::in(['cash', 'bank', 'wallet'])],
            'bank_account_id' => ['nullable', 'uuid', $own('accounting_bank_accounts')],
            'supplier_id' => ['nullable', 'uuid', $own('suppliers')],
            'corporate_client_id' => ['nullable', 'uuid', $own('corporate_clients')],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> validated data with the branch filled in (the branch the user is working in) */
    public function entry(): array
    {
        $d = $this->validated();
        $d['branch_id'] = $d['branch_id'] ?? app(CurrentTenant::class)->branchId();

        if ($d['branch_id'] === null) {
            abort(422, 'Pick a branch first.');
        }

        return $d;
    }
}
