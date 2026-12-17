<?php

namespace App\Http\Requests\Lab;

use App\Models\Result\AnalyzerImage;
use Illuminate\Validation\Rule;

class AnalyzerImageRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'print_on_report' => ['sometimes', 'boolean'], 'kind' => ['sometimes', Rule::in(AnalyzerImage::KINDS)], 'label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'order_id' => ['sometimes', 'uuid'], 'order_item_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
