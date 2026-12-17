<?php

namespace App\Http\Requests\Lab;

class AnalyzerAcceptRequest extends LabRequest
{
    public function rules(): array
    {
        return ['parameter_id' => ['nullable', 'uuid'], 'order_item_id' => ['nullable', 'uuid'], 'value' => ['nullable', 'string', 'max:2000'], 'remember_mapping' => ['boolean']];
    }
}
