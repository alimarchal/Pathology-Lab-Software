<?php

namespace App\Http\Requests\Analyzer;

use App\Models\Inventory\Instrument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class AcceptMapSuggestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Instrument::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['choices' => ['required', 'array', 'min:1', 'max:200'], 'choices.*.analyzer_code' => ['required', 'string', 'max:40'], 'choices.*.parameter_id' => ['required', 'uuid']];
    }
}
