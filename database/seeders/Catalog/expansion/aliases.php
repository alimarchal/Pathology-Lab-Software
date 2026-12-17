<?php

// Extra aliases for tests that already exist in the main catalog files (verify-by-eye names that are truly the same assay and method;
// see docs/research/full-gap-resolution.csv). Create-if-missing; never removes an alias (removals live in retired.php).
// Clinical review 2 removed: HBV/HCV/HIV 'NAT' (qualitative vs quantitative ambiguity), HEPSCR hepatitis package (rapid vs CLIA), MALB 'Urine Albumin (Spot)'
// (now UALBSPOT), U24VMA catecholamine group, ICT anti-D titre (now ANTIDTIT), FIBMONO 'Fibrin (out source)' (unverified guess).
return [
    'HDVAB' => ['Anti-HDV', 'Anti-Hepatitis D antibody'],
    'MIXING' => ['APTT Based Clotting Factor Inhibitor Screening', 'Inhibitor screen (APTT mixing)'],
    'MYOSITIS' => ['Autoimmune Profile for Inflammatory Myopathies'],
    'BX-LARGE' => ['Biopsy for H/P (Amputation) with History', 'Amputation specimen'],
    'CYTOGEN' => ['Cytogenetic Study for Hematological Malignancies'],
    // S5: CVS / prenatal thalassaemia is a different specimen (AMN) and urgency: it resolves to the prenatal known-mutation test, not the blood test
    'PNDKFM' => ['DNA Mutation for Beta Thalassaemia in CVS', 'Prenatal thalassemia'],
    'HBGENPAN' => ['Thalassaemia Genetic Profile in Blood With History'],
    'ENA' => ['ENA Quantrix IgG'],
    'IHC-LYMPH' => ['Lymphoma panel'],
    'IHC-SINGLE' => ['Immuno-Chemistry (Slides / Blocks)', 'Immuno-Chemistry (Bone Marrow Trephine) with History'],
    'URK' => ['Ketones (Spot Urine)'],
    'METAN' => ['Plasma Free Metanephrine', 'Plasma Free Metanephrines'],
    'FXIII' => ['Urea Clot Lysis (Factor XIII Screening)'],
    'U24CA' => ['Metabolic Studies for Stone', 'Stone risk 24 h urine'],
    'NBS' => ['Newborn Metabolic Screening', 'Newborn Metabolic Disorders Screening', 'New born screening profile', 'Newborn screening profile (NBS1)'],
    'BRCA' => ['BRCA 1/2 Genetic Analysis by NGS'],
    'FLUID-RE' => ['Pseudopancreatic cyst Fluid RE', 'Cyst fluid R/E'],
];
