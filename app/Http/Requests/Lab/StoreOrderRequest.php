<?php

namespace App\Http\Requests\Lab;

use App\Services\Lab\PaymentService;
use App\Support\Access\OptionalOrderFields;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreOrderRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'patient_id' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.type' => ['required', 'in:test,package'], 'items.*.id' => ['required', 'uuid'],
            // only for a test that has no price, and only honoured for holders of orders.price_override (PricingService)
            'items.*.price' => ['nullable', 'numeric', 'gt:0', 'max:99999999'], 'items.*.save_as_price' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'in:routine,urgent,stat'],
            'referrer_id' => ['nullable', 'uuid'], 'corporate_client_id' => ['nullable', 'uuid'], 'collection_centre_id' => ['nullable', 'uuid'], 'price_list_id' => ['nullable', 'uuid'],
            'clinical_notes' => ['nullable', 'string', 'max:2000'], 'collect_now' => ['boolean'], 'repeat_note' => ['nullable', 'string', 'max:255'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'discount' => ['nullable', 'array'], 'discount.mode' => ['required_with:discount', 'in:percent,amount'], 'discount.value' => ['required_with:discount', 'numeric', 'gt:0', 'max:99999999'], 'discount.type' => ['nullable', 'string', 'max:40'], 'discount.reason' => [Rule::requiredIf(fn () => $this->filled('discount') && ! $this->filled('discount.type')), 'nullable', 'string', 'min:3', 'max:255'],
            // bill the order to insurance (module must be on): the member's coverage, optionally a specific pre-authorisation
            'insurance' => ['nullable', 'array'], 'insurance.patient_coverage_id' => ['required_with:insurance', 'uuid'], 'insurance.preauth_id' => ['nullable', 'uuid'],
            'payments' => ['nullable', 'array', 'max:6'],
            'payments.*.method' => ['required', Rule::in(PaymentService::METHODS)], 'payments.*.amount' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'payments.*.reference' => ['nullable', 'string', 'max:80'],
            'home_collection' => ['nullable', 'array'],
            'home_collection.address' => ['required_with:home_collection', 'string', 'max:500'], 'home_collection.city' => ['nullable', 'string', 'max:100'],
            'home_collection.scheduled_date' => ['required_with:home_collection', 'date', 'after_or_equal:today'], 'home_collection.slot_start' => ['nullable', 'date_format:H:i'], 'home_collection.slot_end' => ['nullable', 'date_format:H:i'],
            'home_collection.phlebotomist_id' => ['nullable', 'uuid'], 'home_collection.contact_phone' => ['nullable', 'string', 'max:30'], 'home_collection.visit_charge' => ['nullable', 'numeric', 'min:0'],
            'home_collection.latitude' => ['nullable', 'numeric', 'between:-90,90'], 'home_collection.longitude' => ['nullable', 'numeric', 'between:-180,180'], 'home_collection.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** A field of a switched-off feature, or one this user may not use, is refused even if a hand-made request sends it. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            foreach (OptionalOrderFields::denied($this->user(), $this->all()) as $key) {
                $v->errors()->add($key, 'This option is not available to you.');
            }
        });
    }
}
