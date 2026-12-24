<?php

// Batch B of the web-sourced numeric reference ranges (haematology, coagulation, urine, 24 h urine). Same data format and rules as sourced_ranges.php.
// Every number below was read on the cited MedlinePlus page in the 2026-12-20 session (pages fetched directly, not from search snippets); nothing is
// derived, converted or averaged. The pages state no age limit for most values, so adult bands start at 18 y (the catalogue's adult boundary) and
// the pages' own words "newborn" / "infant" are mapped to 0-28 d / 28 d-1 y (WHO neonatal period; the page gives no day count, a pathologist confirms).
// Where two MedlinePlus pages disagree (adult Hb/RBC/MCV/MCH, spot vs 24 h urine protein) nothing is shipped. Details: docs/research/ranges-batch-b.md.

$fetched = '2026-12-20';
$mlp = fn (string $title, string $url) => "US National Library of Medicine, MedlinePlus Medical Encyclopedia: {$title}. {$url}. Reference value as published; the page states that normal values vary slightly between laboratories and that some labs use different measurements or specimens. Looked up {$fetched}. Pathologist to verify against the lab's own method.";
$src = fn (string $title, string $url) => ['type' => 'textbook', 'year' => null, 'citation' => $mlp($title, $url)];
$base = 'https://medlineplus.gov/ency/article/';

return [
    'sources' => [
        'mlp_diff' => $src('Blood differential test (percentage of all white cells)', $base.'003657.htm'),
        'mlp_hb' => $src('Hemoglobin test (newborn and infant values)', $base.'003645.htm'),
        'mlp_hct' => $src('Hematocrit test (newborn and infant values)', $base.'003646.htm'),
        'mlp_esr' => $src('ESR, erythrocyte sedimentation rate (Westergren method; newborn and adults under 50 years)', $base.'003638.htm'),
        'mlp_hbep' => $src('Hemoglobin electrophoresis (adult HbA, HbA2, HbF; HbF in newborns and in children over 6 months)', $base.'003639.htm'),
        'mlp_hapto' => $src('Haptoglobin blood test', $base.'003634.htm'),
        'mlp_aec' => $src('Eosinophil count, absolute', $base.'003649.htm'),
        'mlp_fdp' => $src('Fibrin degradation products blood test', $base.'003655.htm'),
        'mlp_freehb' => $src('Serum free hemoglobin test (plasma or serum)', $base.'003677.htm'),
        'mlp_bt' => $src('Bleeding time', $base.'003656.htm'),
        'mlp_pt' => $src('Prothrombin time (PT), people not taking warfarin; reagent dependent', $base.'003652.htm'),
        'mlp_ptt' => $src('Partial thromboplastin time (PTT); reagent dependent', $base.'003653.htm'),
        'mlp_factor2' => $src('Factor II (prothrombin) assay, percent of lab control or reference value', $base.'003674.htm'),
        'mlp_factor5' => $src('Factor V assay, percent of lab control or reference value', $base.'003675.htm'),
        'mlp_factor7' => $src('Factor VII assay, percent of lab control or reference value', $base.'003676.htm'),
        'mlp_factor8' => $src('Factor VIII assay, percent of lab control or reference value', $base.'003678.htm'),
        'mlp_factor9' => $src('Factor IX assay, percent of lab control or reference value', $base.'003679.htm'),
        'mlp_factor10' => $src('Factor X assay, percent of lab control or reference value', $base.'003680.htm'),
        'mlp_factor12' => $src('Factor XII assay, percent of lab control or reference value', $base.'003681.htm'),
        'mlp_urine24vol' => $src('Urine 24-hour volume (with a normal fluid intake of about 2 litres per day)', $base.'003425.htm'),
        'mlp_urine24cre' => $src('Creatinine urine test (24-hour urine creatinine, mg per day)', $base.'003610.htm'),
        'mlp_urine24cit' => $src('Citric acid urine test (24-hour citrate)', $base.'003618.htm'),
        'mlp_5hiaa' => $src('5-HIAA urine test (24-hour)', $base.'003612.htm'),
        'mlp_urine24cu' => $src('24-hour urine copper test', $base.'003604.htm'),
        'mlp_uamy' => $src('Amylase urine test (female and male values)', $base.'003607.htm'),
    ],

    'ranges' => [
        // differential, percent of all white cells
        'CBC.NEUP' => [['A 18y- 40 60', 'mlp_diff']],
        'DLC.NEUP' => [['A 18y- 40 60', 'mlp_diff']],
        'CBC.LYMP' => [['A 18y- 20 40', 'mlp_diff']],
        'DLC.LYMP' => [['A 18y- 20 40', 'mlp_diff']],
        'CBC.MONP' => [['A 18y- 2 8', 'mlp_diff']],
        'DLC.MONP' => [['A 18y- 2 8', 'mlp_diff']],
        // newborn and infant haemoglobin / haematocrit (adult bands already exist in the data files)
        'CBC.HB' => [['A 0d-28d 14 24', 'mlp_hb'], ['A 28d-1y 9.5 14', 'mlp_hb']],
        'CBC.HCT' => [['A 0d-28d 45 61', 'mlp_hct'], ['A 28d-1y 32 42', 'mlp_hct']],
        // ESR, Westergren: newborn and adults under 50 y (men over 50 y and women over 50 y already exist)
        'ESR.ESR' => [['A 0d-28d 0 2', 'mlp_esr'], ['M 18y-50y 0 15', 'mlp_esr'], ['F 18y-50y 0 20', 'mlp_esr']],
        // haemoglobin fractions
        'HBEP.HBA' => [['A 18y- 95 -', 'mlp_hbep']],
        'HBEP.HBA2' => [['A 18y- 2 3', 'mlp_hbep']],
        'HBEP.HBF' => [['A 0d-28d 50 80', 'mlp_hbep'], ['A 6m-18y 1 2', 'mlp_hbep'], ['A 18y- 0.8 2', 'mlp_hbep']],
        'HAPTO.HAPTO' => [['A 18y- 41 165', 'mlp_hapto']],
        'AEC.AEC' => [['A 18y- - 500', 'mlp_aec']],
        // coagulation
        'FDP.FDP' => [['A 18y- - 10', 'mlp_fdp']],
        'FREEHB.FREEHB' => [['A 18y- - 30', 'mlp_freehb']],
        'BTCT.BT' => [['A 18y- 1 9', 'mlp_bt']],
        'PT.PT-PAT' => [['A 18y- 11 13.5', 'mlp_pt']],
        'APTT.APTTT' => [['A 18y- 25 35', 'mlp_ptt']],
        'FACII.FACII' => [['A 18y- 50 200', 'mlp_factor2']],
        'FACV.FACV' => [['A 18y- 50 200', 'mlp_factor5']],
        'FVII.FVII' => [['A 18y- 50 200', 'mlp_factor7']],
        'FVIII.FVIII' => [['A 18y- 50 200', 'mlp_factor8']],
        'FIX.FIX' => [['A 18y- 50 200', 'mlp_factor9']],
        'FACX.FACX' => [['A 18y- 50 200', 'mlp_factor10']],
        'FXII.FXII' => [['A 18y- 50 200', 'mlp_factor12']],
        // 24 h urine and urine chemistry
        'U24CREAT.U24-VOL' => [['A 18y- 800 2000', 'mlp_urine24vol']],
        'U24ELEC.U24-VOL' => [['A 18y- 800 2000', 'mlp_urine24vol']],
        'U24PRO.U24-VOL' => [['A 18y- 800 2000', 'mlp_urine24vol']],
        'U24CA.U24-VOL' => [['A 18y- 800 2000', 'mlp_urine24vol']],
        'U24UREA.U24-VOL' => [['A 18y- 800 2000', 'mlp_urine24vol']],
        'U24CREAT.U24-CRE' => [['A 18y- 500 2000', 'mlp_urine24cre']],
        'U24ACR.U24A-C' => [['A 18y- 500 2000', 'mlp_urine24cre']],
        'U24CA.U24-CIT' => [['A 18y- 320 -', 'mlp_urine24cit']],
        'U5HIAA.U5HIAA' => [['A 18y- 2 9', 'mlp_5hiaa']],
        'U24CU.U24CU' => [['A 18y- 10 30', 'mlp_urine24cu']],
        'UAMY.UAMY' => [['F 18y- 21 447', 'mlp_uamy'], ['M 18y- 16 491', 'mlp_uamy']],
    ],
];
