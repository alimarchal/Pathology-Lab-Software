<?php

// Batch F of web-sourced numeric ranges: clinical chemistry and endocrinology items whose catalog rows were text-only.
// Same consumer and rules as sourced_ranges.php (merged by TestCatalogSeeder::loadSourced; a TEST.PARAM key may appear in only one batch file).
//
// METHOD (consensus ranges, docs/research/ranges-batch-f.md): an interval is shipped only when two independent public sources, each page READ
// directly in the 2026-12-20 session (MedlinePlus and Cleveland Clinic pages fetched and parsed), print the same numbers (equal or within rounding).
// Nothing comes from memory, a competitor lab or a unit conversion. Every row stays needs_review / unverified.

$fetchedF = '2026-12-20';
$tail = 'Typical interval; varies by method and population; each lab must verify with its own method/insert. Pathologist to verify.';
$mk = fn (string $what, string $urls, string $note = '', string $type = 'textbook') => ['type' => $type, 'year' => null,
    'citation' => "Consensus of public reference sources (both pages read directly, looked up {$fetchedF}): {$what}. Sources: {$urls}.".($note === '' ? '' : " {$note}")." {$tail}"];

return [
    'sources' => [
        'f_lipase' => $mk('Serum lipase, adult 0-160 U/L (MedlinePlus Lipase test: in general 0 to 160 U/L; Cleveland Clinic lipase blood test and pancreas blood test pages: 0 to 160 U/L)', 'https://medlineplus.gov/ency/article/003465.htm ; https://my.clevelandclinic.org/health/diagnostics/lipase-blood-test', 'Both pages say labs vary. Method-dependent: many analysers print a lower upper limit (the catalog previously carried 13-60 U/L from another method).'),
        'f_ast' => $mk('Serum AST, adult 8-33 U/L (MedlinePlus AST blood test and Comprehensive metabolic panel: 8 to 33 U/L; Cleveland Clinic AST blood test: one common reference range 8 to 33 U/L)', 'https://medlineplus.gov/ency/article/003472.htm ; https://my.clevelandclinic.org/health/diagnostics/22147-aspartate-transferase-ast', 'Not fully independent: UCSF Health reproduces the MedlinePlus text. Cleveland Clinic liver function page lists 0-35 U/L and many analysers print sex-specific limits (about 40 male, 32 female), so the interval is method-dependent.'),
        'f_prl' => $mk('Serum prolactin, men below 20 ng/mL and non-pregnant women below 25 ng/mL (MedlinePlus prolactin blood test; Cleveland Clinic prolactin page: women who are not pregnant or breastfeeding)', 'https://medlineplus.gov/ency/article/003718.htm ; https://my.clevelandclinic.org/health/body/prolactin', 'Upper limits only. Pregnancy and lactation values are far higher (MedlinePlus below 500; Cleveland Clinic 80-400 ng/mL) and are not encoded.'),
        'f_fsh' => $mk('Serum FSH, adult men 1.5-12.4 mIU/mL (MedlinePlus FSH blood test; Cleveland Clinic FSH article)', 'https://medlineplus.gov/ency/article/003710.htm ; https://my.clevelandclinic.org/health/articles/24638-follicle-stimulating-hormone-fsh', 'Men only: both pages split women by menstruating (4.7-21.5) and post-menopausal (25.8-134.8) status, not by age, so no female band is encoded.'),
    ],

    'ranges' => [
        'LIP.LIP' => [['A 18y- 0 160', 'f_lipase']],
        'AST.AST' => [['A 18y- 8 33', 'f_ast']],
        'FERTM.PRL' => [['M 18y- - 20', 'f_prl'], ['F 18y- - 25', 'f_prl']],
        'FERTM.FSH' => [['M 18y- 1.5 12.4', 'f_fsh']],
    ],
];
