<?php

// Extra data-DSL helpers for the catalog expansion (docs/research/full-gap-resolution.csv). No DB access here.
// Assay-specific analytes get NO invented number: a text-only range that says "use the manufacturer insert / lab-established range".
// Such ranges are tagged source_type manufacturer_insert_required by App\Support\Lab\RangeProvenance (verified_from_primary_source stays false).

require_once __DIR__.'/../helpers.php';

if (! function_exists('AR')) {
    /** text-only range for assay-specific analytes (no number) */
    function AR(string $note = 'Per manufacturer insert / lab-established range'): array
    {
        return ["A 0d- - - - -|$note"];
    }

    /** numeric assay-specific analyte without a number */
    function ASY(string $code, string $name, string $cat, string $sample, string $cont, int $tat, string $unit, int $dec, array $o = []): array
    {
        return S($code, $name, $cat, $sample, $cont, $tat, $unit, $dec, AR(), $o);
    }

    /** send-out test with a free-text result and interpretation (no range) */
    function SOT(string $code, string $name, string $cat, string $sample, string $cont, int $tat, array $o = []): array
    {
        return T($code, $name, $cat, $sample, $cont, $tat, [X($code.'-R', 'Result'), X($code.'-C', 'Interpretation / Comment')], ['out' => true] + $o);
    }

    /** send-out detected / not detected test (PCR, toxicology confirmation) */
    function SOD(string $code, string $name, string $cat, string $sample, string $cont, int $tat, array $o = []): array
    {
        return T($code, $name, $cat, $sample, $cont, $tat, [O($code.'-R', 'Result', ['Not detected', '!Detected'], 'Not detected'), X($code.'-C', 'Comment / Detected Analytes')], ['out' => true] + $o);
    }

    /** serology antibody / antigen: option result + free-text value (cut-offs are kit-specific, so no numeric range) */
    function AB(string $code, string $name, string $cat, int $tat, array $o = [], string $sample = 'SER', string $cont = 'SST'): array
    {
        return T($code, $name, $cat, $sample, $cont, $tat, [
            O($code.'-R', 'Result', ['Negative', '!Positive', '!Equivocal'], 'Negative'), X($code.'-V', 'Value / Titre (per kit)'),
        ], $o);
    }

    /** timed-sample test: one numeric parameter per time point, same unit and no number per point */
    function TIMED(string $code, string $name, string $cat, string $sample, string $cont, int $tat, string $unit, int $dec, array $points, array $o = [], array $extra = []): array
    {
        $params = [];
        foreach ($points as $suffix => $label) {
            $params[] = N($code.'-'.$suffix, $label, $unit, $dec, AR('Per manufacturer insert / lab protocol; interpret against the dynamic-test criteria'));
        }

        return T($code, $name, $cat, $sample, $cont, $tat, array_merge($params, $extra), $o);
    }
}
