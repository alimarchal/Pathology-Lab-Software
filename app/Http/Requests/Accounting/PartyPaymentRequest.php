<?php

namespace App\Http\Requests\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PartyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('accounting.payments_create');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);

        return [
            'branch_id' => ['required', 'uuid', $own('branches')],
            'party_type' => ['required', Rule::in(['supplier', 'referrer', 'patient', 'corporate'])],
            'entity_id' => ['required', 'uuid'],
            'direction' => ['required', Rule::in(['pay', 'receive'])],
            'method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'cheque', 'wallet', 'online'])],
            'bank_account_id' => ['nullable', 'uuid', $own('accounting_bank_accounts')],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
