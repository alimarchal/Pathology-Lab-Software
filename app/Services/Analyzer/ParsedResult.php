<?php

namespace App\Services\Analyzer;

/** One analyte value as sent by an instrument, before any mapping to a catalog parameter. */
final readonly class ParsedResult
{
    public function __construct(
        public ?string $barcode,
        public string $code,
        public string $value,
        public ?string $unit = null,
        public ?string $flag = null,
        public ?string $referenceRange = null,
        public ?string $status = null,
    ) {}
}
