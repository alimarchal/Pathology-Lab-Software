<?php

// Batch D of the CONSENSUS reference ranges: haematology, coagulation, urine, body fluids. Each interval below was seen in this session in at least TWO
// independent public sources (hospital / reference-laboratory test directories, NHS trust pages, textbooks). The publishers' hosts were not directly
// fetchable from the build environment, so the numbers are taken from the quoted text of WebSearch results (said so in each citation).
// Same format and rules as sourced_ranges.php. Keys must never repeat a key of another sourced_ranges*.php (TestCatalogSeeder::loadSourced throws).

$fetched = '2026-12-20';
$note = "Typical interval; varies by method/analyser and population; each lab must verify with its own method. Read from the text WebSearch quoted from each page (the page itself was not fetchable). Looked up {$fetched}. Pathologist to verify.";
$cit = fn (string $what, string $sources) => "{$what}. Sources agreeing on the interval: {$sources}. {$note}";

return [
    'sources' => [
        'cons_rdwsd' => ['type' => 'textbook', 'year' => null, 'citation' => $cit('RDW-SD (red cell distribution width as standard deviation), adults, 39 to 46 fL', 'Cleveland Clinic Journal of Medicine RDW review https://www.ccjm.org/content/ccjom/86/3/167.full.pdf; Rupa Health RDW-SD guide https://www.rupahealth.com/post/rdw-sd-testing-top-tests-and-understanding-results; encyclopedia.pub RDW entry https://encyclopedia.pub/entry/history/compare_revision/52529. One continuing-education page (labce.com) prints 40.0 to 55.0 fL, an outlier that is not used. Reagent/analyser dependent')],
        'cons_ddimer' => ['type' => 'textbook', 'year' => null, 'citation' => $cit('D-dimer, quantitative, adult upper limit below 0.5 ug/mL FEU (= 500 ng/mL FEU, a x1000 unit change only)', 'OHSU Lab Services D-Dimer https://www.ohsu.edu/lab-services/d-dimer-pe-or-dic (below 0.500 ug/mL FEU); University of Washington Lab Medicine Test Guide D-Dimer Quantitative https://dlmp.uw.edu/test-guide/view/DDI (below 0.5 mcg/mL FEU). Applies to FEU-calibrated assays only (D-dimer unit assays read about half); age-adjusted cut-offs exist for over 50 y and are not encoded. Reagent/analyser dependent')],
        'cons_protc' => ['type' => 'textbook', 'year' => null, 'citation' => $cit('Protein C activity, adults, 70 to 140 %', 'York and Scarborough Teaching Hospitals NHS coagulation reference sheet https://www.yorkhospitals.nhs.uk/seecmsfile/?id=3386 (70 to 140 IU/dL); Empendium (McMaster Textbook of Internal Medicine) Protein C and Protein S https://empendium.com/mcmtextbook/chapter/B31.1269.3.7.46. (70 to 140 %). ARUP prints 83 to 168 % for its own functional assay, so the interval is method dependent. Reagent/analyser dependent')],
        'cons_fxi' => ['type' => 'textbook', 'year' => null, 'citation' => $cit('Factor XI activity, adults, 50 to 150 %', 'University of Michigan Health Michigan Medicine Laboratories https://mlabs.umich.edu/tests/coagulation-factor-11-assay (50 to 150 %); University of Washington Lab Medicine Test Guide Factor XI Activity https://dlmp.uw.edu/test-guide/view/F11 (50 to 150 %, ages 1 y and over). Mayo (55 to 150 %) and Labcorp (60 to 150 %) print slightly different lower limits. Reagent/analyser dependent')],
        'cons_csflac' => ['type' => 'textbook', 'year' => null, 'citation' => $cit('CSF lactate, adults 19 y and over, 1.1 to 2.4 mmol/L', 'Gloucestershire Hospitals NHS Foundation Trust Lactate (CSF) https://www.gloshospitals.nhs.uk/our-services/services-we-offer/pathology/tests-and-investigations/lactate-csf; University Hospitals Birmingham NHS Lactate CSF https://www.uhb.nhs.uk/services/pathology/tests-and-ordering-draft/pathology-tests-database/clinical-biochemistry/lactate-csf/ (both cite Leen et al. 2012 age-specific CSF lactate study). A Sussex pathology page prints 1.0 to 2.1 mmol/L for a Roche kit, so the interval is method dependent')],
        'cons_u24alb' => ['type' => 'textbook', 'year' => null, 'citation' => $cit('Albumin, 24-hour urine, adults, normal below 30 mg/24 h (microalbuminuria 30 to 300 mg/24 h)', 'Mayo Clinic Laboratories Albumin 24 Hour Urine https://www.mayocliniclabs.com/test-catalog/overview/606718/albumin-24-hour-urine (below 30 mg/24 h); Labcorp Albumin 24 Hour Urine https://www.labcorp.com/test-menu/31266/albumin-24-hour-urine (0 to 29 mg/day). Upper limit only')],
    ],

    'ranges' => [
        'CBC.RDWSD' => [['A 18y- 39 46', 'cons_rdwsd']],
        'DDIMER.DDIMER' => [['A 18y- - 500', 'cons_ddimer']],
        'PROTC.PROTC' => [['A 18y- 70 140', 'cons_protc']],
        'FXI.FXI' => [['A 18y- 50 150', 'cons_fxi']],
        'CSF-LAC.CSF-LAC' => [['A 19y- 1.1 2.4', 'cons_csflac']],
        'U24ACR.U24A-A' => [['A 18y- - 30', 'cons_u24alb']],
    ],
];
