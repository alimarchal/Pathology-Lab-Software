<?php

namespace App\Services\Analyzer;

final readonly class ParsedMessage
{
    /**
     * @param  list<ParsedResult>  $results
     * @param  list<ParsedImage>  $images
     * @param  int  $imageErrors  pictures announced but not decodable (bad base64, wrong encoding, over the size cap)
     */
    public function __construct(
        public string $format,
        public ?string $controlId,
        public ?string $runId,
        public array $results,
        public array $images = [],
        public int $imageErrors = 0,
    ) {}

    public function firstBarcode(): ?string
    {
        foreach ([...$this->results, ...$this->images] as $r) {
            if ($r->barcode !== null && $r->barcode !== '') {
                return $r->barcode;
            }
        }

        return null;
    }
}
