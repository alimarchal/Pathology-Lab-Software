<?php

// Aliases the expansion removes from existing tests (patient-safety fixes; applied by `lab:seed-catalog --refresh`).
return [
    'aliases' => [
        'PROBNP' => ['BNP', 'Heart failure marker'],                                    // BNP is a different assay with different thresholds (test BNP)
        'HBVQ' => ['HBV PCR', 'Hepatitis B PCR'],               // ambiguous: qualitative vs quantitative must be explicit
        'HCVQ' => ['HCV PCR'],
        'QUANTI' => ['IGRA'],                                   // T-SPOT.TB is another IGRA: the generic alias must not resolve to QuantiFERON only
        // clinical review 2 (docs/catalog-domain-review-2.md): aliases that resolve a request to the wrong assay / specimen
        'HBVQL' => ['HBV NAT'], 'HCVQL' => ['HCV NAT'], 'HIVQL' => ['HIV NAT'],   // S1: NAT is used for viral load too
        'HEPSCR' => ['Screening Package of Hepatitis (B & C)'], // S2: rapid ICT card vs laboratory immunoassay
        'MALB' => ['Urine Albumin (Spot)'],                     // S3: ACR in mg/g, not a spot concentration (UALBSPOT)
        'U24VMA' => ['Catecholamines Group of Tests (24 Hrs Urine)'], // S4: adrenaline / noradrenaline / dopamine are not reported
        'THALMUT' => ['DNA Mutation for Beta Thalassaemia in CVS', 'Thalassaemia Genetic Profile in Blood With History', 'Prenatal thalassemia'], // S5: prenatal CVS is a different specimen
        'FIBMONO' => ['Fibrin (out source)'],                   // S6: unverified guess
        'ICT' => ['Rh Antibody Titre', 'Anti-D titre'],         // S7: anti-D titre is a numeric critical test (ANTIDTIT)
        'FACII' => ['Prothrombin activity'],                    // S11: used for PT in many labs
        'BUNCR' => ['Urea creatinine ratio'],                   // S12: different numeric scale
        'PORPHB' => ['Erythrocyte protoporphyrin'],             // S13: EPP / ZPP is another assay
        'INSTIME' => ['Insulin (1 Hrs after 75 Grams Glucose)', 'Insulin (2 Hrs after 75 Grams Glucose)', 'Insulin (3 Hrs after 75 Grams Glucose)'], // S14: single time point would order the series
        'URSTIME' => ['Urine Sugar 1 Hrs', 'Urine Sugar 1½ Hrs', 'Urine Sugar 2 Hrs', 'Urine Sugar 2½ Hrs', 'Urine Sugar 3 Hrs', 'Urine Sugar ½ Hrs'],
        'TYPHPCR' => ['Typhoid pcr with culture'],              // S15: culture is a separate test
        'TPMTGEN' => ['TPMT'], 'DPYDGEN' => ['DPD deficiency test'], // S16: enzyme-activity phenotype is another test
        'USG-PELVIS-F' => ['USG pelvis'],                       // S51: a male patient could not find the right order
        'EOSCOU' => ['Sputum eosinophils', 'Eosinophil Count (Sputum)'], // S35: sputum has its own test and container (EOSSPT)
    ],
    // ---- data audit resolution (docs/research/data-audit.csv; applied by `lab:seed-catalog --refresh`; nothing is ever deleted: orders, results and prices keep their rows)
    // test code => surviving test code (names + aliases move there) or null (no safe merge target). The row is deactivated and leaves every package.
    'tests' => [
        'HAMS' => null,                // historical; superseded by flow cytometry (FLOWPNH), which is a different test
        'LECELL' => null,              // obsolete (replaced by ANA / anti-dsDNA)
        'TBAB' => null,                // TB serology: WHO strong recommendation against commercial serodiagnostic tests
        'SOD' => null, 'PROC3' => null, // research / no validated interval
        'FOODIGG' => null,             // not a validated test (AAAAI / EAACI / CSACI)
        'LIFEGEN' => null,             // no clinical validity
        'UD-MQL' => null, 'UD-PPX' => null, // withdrawn / negligible-use drugs
        'ADA' => null,                 // ambiguous fluid: ADA-PL and ADA-CSF carry the cut-offs, so no alias is guessed
        'MYCODOTG' => 'MYCOIGG', 'MYCODOTM' => 'MYCOIGM',
        'DOP-SINGSH' => null, 'USG-ANTEFE' => 'USG-OB2', 'MRI-SPECPR' => null,
        'TUBP' => 'FL-HSG', 'CT-ALLJOIN' => 'CT-BONEJOI',
    ],
    // new code => old code (renamed in place, the old code stays as an alias)
    'test_code_renames' => ['CARD-ETT' => 'RC-ETTTEST'],
    // "TEST.NEWCODE" => old parameter code (code collisions: plateletcrit vs procalcitonin, PT result vs PTT)
    'parameter_renames' => ['CBC.PLTCRIT' => 'PCT', 'PT.PT-PAT' => 'PTT'],
    'packages' => ['PKG-CHEM7' => 'PKG-BMP'],
    // analyte codes whose SI conversion rested on an assumed molecular weight (galectin-3 has no fixed one): soft-deleted on refresh
    'unit_conversions' => ['GAL3'],
    'package_code_renames' => ['PKG-HEPSCR' => 'PKG-HEPB'],
    'options' => ['MANTOUX.MANTOUX' => ['Negative (< 10 mm)', 'Positive (>= 10 mm)']],
];
