<?php

require_once __DIR__.'/helpers.php';

// Free-text molecular / genetic and special interpretive reports. No result is pre-filled; only neutral limitation wording.
$limit = 'This result should be interpreted together with clinical and other laboratory findings. A negative result does not exclude the condition.';

return [
    ttpl('MOL-GEN', 'Molecular / Genetic Test Report', 'other', [
        tsec('clinical', 'Clinical Indication / Family History'),
        tsec('specimen', 'Specimen Type / Quality', null, true),
        tsec('method', 'Method / Assay Used', null, true),
        tsec('targets', 'Target(s) / Gene(s) / Region(s) Analysed'),
        tsec('result', 'Result', null, true),
        tsec('interpretation', 'Interpretation', null, true),
        tsec('limitations', 'Limitations', $limit),
    ], ['dept' => 'MOL', 'tests' => ['HCVGT', 'RESPPANEL', 'HCVRESIST', 'MTBLPA', 'CALR', 'FLT3', 'CYTOGEN', 'EGFRMUT', 'KRAS', 'BRCA', 'HLATYPE', 'MTHFR', 'FVL', 'THALMUT', 'FRAGILEX', 'Y-MICRO', 'PATERN'],
        'recommendation' => 'Genetic counselling is advised where the result has hereditary or reproductive implications.',
        'desc' => 'Generic free-text molecular report. Variant nomenclature (HGVS) and classification system are entered by the reporter; none are seeded.']),

    ttpl('SP-INTERP', 'Special Investigation - Interpretive Report', 'other', [
        tsec('clinical', 'Clinical History / Indication'),
        tsec('specimen', 'Specimen / Method', null, true),
        tsec('findings', 'Findings / Pattern', null, true),
        tsec('interpretation', 'Interpretation', null, true),
        tsec('comment', 'Comment', $limit),
    ], ['dept' => null, 'tests' => ['IFES', 'IFEU', 'ABID', 'RHGENO', 'AMINOA', 'NBS'],
        'desc' => 'Immunofixation, red-cell antibody identification, Rh genotyping, amino-acid profile and newborn screen free-text reports.']),
];
