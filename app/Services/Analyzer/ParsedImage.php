<?php

namespace App\Services\Analyzer;

/** A picture announced by an instrument: either the decoded bytes (HL7 OBX ED) or a reference to a file in the instrument's drop folder (HL7 RP / ASTM). */
final readonly class ParsedImage
{
    public function __construct(
        public ?string $barcode,
        public string $code,
        public ?string $bytes = null,
        public ?string $reference = null,
        public ?string $declaredType = null,
        public ?string $label = null,
    ) {}
}
