<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;

class RequestAiAnalysisRequest extends LabRequest
{
    public function rules(): array
    {
        return ['order_item_id' => ['nullable', 'uuid']];
    }
}
