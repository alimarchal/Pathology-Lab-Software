<?php

namespace App\Http\Requests\Lab;

use App\Models\Party\Household;
use Illuminate\Validation\Rule;

/** Add a person to a patient's household. Phone, address and city are optional: they are reused from the household when left empty. */
class FamilyMemberRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'sex' => ['required', 'in:male,female,other'],
            'dob' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'age_years' => ['nullable', 'integer', 'between:0,130'], 'age_months' => ['nullable', 'integer', 'between:0,11'], 'age_days' => ['nullable', 'integer', 'between:0,31'],
            'household_relation' => ['required', Rule::in(Household::RELATIONS)],
            'is_guardian' => ['boolean'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{7,30}$/'], 'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:100'],
            'cnic' => ['nullable', 'string', 'max:20', 'regex:/^[0-9\-]{13,15}$/'], 'email' => ['nullable', 'email', 'max:190'], 'guardian_name' => ['nullable', 'string', 'max:150'],
            'blood_group' => ['nullable', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'], 'alert_note' => ['nullable', 'string', 'max:255'],
            'confirm_duplicate' => ['boolean'],
        ];
    }

    public function after(): array
    {
        return [fn ($v) => $this->filled('dob') || $this->filled('age_years') || $this->filled('age_months') || $this->filled('age_days') ? null : $v->errors()->add('dob', 'Enter the date of birth or the age.')];
    }
}
