<?php

// Aliases the expansion removes from existing tests (patient-safety fixes; applied by `lab:seed-catalog --refresh`).
return [
    'aliases' => [
        'PROBNP' => ['BNP'],                                    // BNP is a different assay with different thresholds (test BNP)
        'HBVQ' => ['HBV PCR', 'Hepatitis B PCR'],               // ambiguous: qualitative vs quantitative must be explicit
        'HCVQ' => ['HCV PCR'],
        'QUANTI' => ['IGRA'],                                   // T-SPOT.TB is another IGRA: the generic alias must not resolve to QuantiFERON only
        // clinical review 2 (docs/catalog-domain-review-2.md): aliases that resolve a request to the wrong assay / specimen
        'PROBNP' => ['Heart failure marker'],                   // S9: generic term, BNP now exists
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
];
