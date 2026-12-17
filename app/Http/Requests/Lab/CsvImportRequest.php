<?php

namespace App\Http\Requests\Lab;

class CsvImportRequest extends LabRequest
{
    public function rules(): array
    {
        return ['instrument_id' => ['required', 'uuid'], 'file' => ['required', 'file', 'max:2048', 'mimes:csv,txt']];
    }
}
