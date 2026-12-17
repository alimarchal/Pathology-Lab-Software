<?php

namespace App\Support\Qr;

/** A rendered QR code: SVG markup plus the geometry the print layout needs. */
final class QrImage
{
    public function __construct(
        public readonly string $svg,
        /** modules per side, without the quiet zone */
        public readonly int $symbolModules,
        /** modules per side, including the quiet zone */
        public readonly int $totalModules,
        /** printed edge length (quiet zone included) in millimetres */
        public readonly float $sizeMm,
        public readonly string $ecc,
        public readonly int $version,
    ) {}

    public function dataUri(): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->svg);
    }

    /** Width of one module on paper, in millimetres. */
    public function moduleMm(): float
    {
        return $this->sizeMm / $this->totalModules;
    }
}
