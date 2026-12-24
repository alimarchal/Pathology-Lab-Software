<?php

// Batch C of web-sourced numeric ranges (clinical chemistry, endocrinology, tumour and cardiac markers): CONSENSUS ranges. An analyte is here only when at least two
// public sources of different publishers (reference laboratories, hospital pathology services, professional-society tables) state the same interval, equal or within
// rounding. Where the sources found disagree beyond rounding nothing is shipped (see docs/research/ranges-batch-c.md for the skipped analytes).
// Evidence base: WebSearch result text that quotes each named publisher in the 2026-12-20 session; the publishers' own hosts were not directly fetchable.
// Same format and consumer as sourced_ranges.php (TestCatalogSeeder::loadSourced). Every band stays condition = needs_review, verified_from_primary_source = false.

$fetchedC = '2026-12-20';
$cons = fn (string $what, string $urls, string $note) => "Consensus of public sources, read as search-result text on {$fetchedC}: {$what}. Sources: {$urls}. {$note} Typical interval; varies by method and population; each lab must verify with its own method/insert. Looked up {$fetchedC}. Pathologist to verify.";
$imm = ' Immunoassay: varies by manufacturer; replace with your insert.';

return [
    'sources' => [
        'c_glucose_fasting' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('Fasting plasma glucose, adults without diabetes, normal below 100 mg/dL (ADA) with 70 mg/dL as the ADA hypoglycaemia threshold taken as the lower limit',
            'https://pmc.ncbi.nlm.nih.gov/articles/PMC11854986/table/T3 and https://www.healthline.com/health/diabetes/fasting-glucose-normal-range', 'A decision-limit style target (ADA); WHO places impaired fasting glucose from 110 mg/dL (6.1 mmol/L), so the WHO upper limit of normal is higher than 99.')],
        'c_ogtt_2h' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('75 g OGTT 2-hour plasma glucose, normal tolerance below 140 mg/dL (impaired glucose tolerance begins at 140 mg/dL in both ADA and WHO criteria)',
            'https://www.labcorp.com/resource/glucose-tolerance-diabetes-mellitus and https://pmc.ncbi.nlm.nih.gov/articles/PMC10516260/table/T5', 'A diagnostic cut-off, not a population interval; non-pregnant adults only.')],
        'c_t4' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('Total T4, adults, 5 to 12 ug/dL',
            'https://www.uclahealth.org/endocrine-center/normal-thyroid-hormone-levels and https://www.ncbi.nlm.nih.gov/books/NBK249/', 'Other labs list 4.5 to 12.5; depends on binding proteins, oestrogen and pregnancy.'.$imm)],
        'c_tsh' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('TSH, adults 20 years and over, 0.3 to 4.2 mIU/L (= uIU/mL); the second source prints 0.27 to 4.2',
            'https://www.mayocliniclabs.com/test-catalog/overview/8939 and https://www.gloshospitals.nhs.uk/our-services/services-we-offer/pathology/tests-and-investigations/thyroid-function-tests-tsh-ft4-ft3/', 'Other sources print 0.4-4.0, 0.45-4.5 or 0.5-5.0; the upper limit rises with age and changes in pregnancy.'.$imm)],
        'c_b12' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('Serum vitamin B12, adults, 180 to 914 ng/L (= pg/mL); below 150 is deficiency and 150 to 400 borderline per Mayo',
            'https://www.mayocliniclabs.com/test-catalog/overview/9156 and https://www.gloshospitals.nhs.uk/our-services/services-we-offer/pathology/tests-and-investigations/vitamin-b12-and-serum-folate/', 'The NHS source prints 145 to 914 with 145 to 180 borderline.'.$imm)],
        'c_folate' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('Serum folate, adults, at or above 4.0 ug/L (= ng/mL); below 4.0 suggests deficiency (lower limit only)',
            'https://www.mayocliniclabs.com/test-catalog/overview/9156 and https://www.gloshospitals.nhs.uk/our-services/services-we-offer/pathology/tests-and-investigations/vitamin-b12-and-serum-folate/', 'A deficiency cut-off rather than an upper-bounded interval.'.$imm)],
        'c_cea' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('CEA, adult non-smokers, up to 3.0 ng/mL (smokers up to 5.0 ng/mL, not encoded)',
            'https://www.mayocliniclabs.com/-/media/it-mmfiles/test%20notifications/4/c/a/8521%20sample%20report%2020161130%20carcinoembryonic%20antigen%20cea%20serum.pdf and https://mlabs.umich.edu/tests/carcinoembryonic-antigen', 'Other labs print below 2.5 or below 3.9 for non-smokers (Quest, Labcorp); not for screening.'.$imm)],
        'c_ca199' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('CA 19-9, adults, below 35 U/mL (the second source prints up to 34); about 5 to 7 percent of people do not make CA 19-9',
            'https://www.mayocliniclabs.com/test-catalog/Overview/800100 and https://lhsc.on.ca/media/9868/download', 'A third lab prints below 40 U/mL; not diagnostic on its own.'.$imm)],
        'c_ace' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('Serum ACE, adults 18 years and over, 16 to 85 U/L',
            'https://www.mayocliniclabs.com/test-catalog/overview/603622 and https://www.ouh.nhs.uk/biochemistry/tests/tests-catalogue/ace.aspx', 'Other labs print 16-65, 20-70 or 9-67 U/L; activity is near zero on ACE inhibitors.')],
        'c_vldl' => ['type' => 'textbook', 'year' => null, 'citation' => $cons('VLDL cholesterol, adults, up to 30 mg/dL (MedlinePlus prints 2 to 30; Cleveland Clinic prints below 30); the lower limit is not encoded',
            'https://medlineplus.gov/ency/article/003494.htm and https://my.clevelandclinic.org/health/articles/24540-vldl-cholesterol', 'Usually estimated as triglycerides divided by 5; unreliable above 400 mg/dL triglycerides.')],
    ],

    'ranges' => [
        'OGTT-INS.OGI-G0' => [['A 18y- 70 99', 'c_glucose_fasting']],
        'OGTT-INS.OGI-G120' => [['A 18y- - 140', 'c_ogtt_2h']],
        'TFT.T4' => [['A 18y- 5 12', 'c_t4']],
        'T4.T4' => [['A 18y- 5 12', 'c_t4']],
        'TSH.TSH' => [['A 18y- 0.3 4.2', 'c_tsh']],
        'TFT.TSH' => [['A 18y- 0.3 4.2', 'c_tsh']],
        'TFT-FREE.TSH' => [['A 18y- 0.3 4.2', 'c_tsh']],
        'PCOS.TSH' => [['A 18y- 0.3 4.2', 'c_tsh']],
        'FERTW.TSH' => [['A 18y- 0.3 4.2', 'c_tsh']],
        'B12.B12' => [['A 18y- 180 914', 'c_b12']],
        'FOLATE.FOLATE' => [['A 18y- 4 -', 'c_folate']],
        'CEA.CEA' => [['A 18y- - 3', 'c_cea']],
        'TM-FEM.CEA' => [['A 18y- - 3', 'c_cea']],
        'TM-MALE.CEA' => [['A 18y- - 3', 'c_cea']],
        'CA199.CA199' => [['A 18y- - 35', 'c_ca199']],
        'ACE.ACE' => [['A 18y- 16 85', 'c_ace']],
        'LIPID.VLDL' => [['A 18y- - 30', 'c_vldl']],
    ],
];
