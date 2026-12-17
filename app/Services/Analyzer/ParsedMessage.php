<?php

namespace App\Services\Analyzer;

final readonly class ParsedMessage
{
    /** @param list<ParsedResult> $results */
    public function __construct(
        public string $format,
        public ?string $controlId,
        public ?string $runId,
        public array $results,
    ) {}

    public function firstBarcode(): ?string
    {
        foreach ($this->results as $r) {
            if ($r->barcode !== null && $r->barcode !== '') {
                return $r->barcode;
            }
        }

        return null;
    }
}
