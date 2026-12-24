<?php

// Numeric reference ranges that were looked up on the web (WebSearch results; the publishers' hosts were not directly fetchable from the build
// environment, see docs/reference-ranges.md "Research log") and that name a citable, public source. Consumed by TestCatalogSeeder::applySourced().
//
// Rules for an entry:
//  - the numbers are copied from the source as stated; nothing is derived, converted or averaged between sources
//  - only the population the source states (adult 18 y and over unless the source names a younger band); text-only paediatric rows stay as they are
//  - the range stays condition = needs_review and verified_from_primary_source = false (a pathologist signs it off in the review screen)
//  - 'type' must be one of RangeProvenance::TYPES; 'textbook' is the nearest type for a published reference / guideline table
//  - the citation names the publisher, the title, the URL and the fetch date; it never names a page, DOI or PMID (RangeProvenanceTest)
// Keys of 'ranges' are "TESTCODE.PARAMCODE"; each value is a list of range strings in the helpers.php DSL ("SEX AGE LOW HIGH CRIT_LOW CRIT_HIGH").
// A text-only row of the data files that overlaps a sourced band is clipped to the part the sourced band does not cover.

$fetched = '2026-12-19';
$mlp = fn (string $title, string $url) => "US National Library of Medicine, MedlinePlus: {$title}. {$url}. Adult reference value as published; the page states that normal values vary slightly between laboratories. Looked up {$fetched}. Pathologist to verify against the lab's own method.";

return [
    'sources' => [
        'mlp_bilirubin' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Bilirubin blood test (direct/conjugated bilirubin, adults)', 'https://medlineplus.gov/ency/article/003479.htm')],
        'mlp_bun' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('BUN blood test (blood urea nitrogen, adults)', 'https://medlineplus.gov/ency/article/003474.htm')],
        'mlp_fibrinogen' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Fibrinogen blood test', 'https://medlineplus.gov/ency/article/003650.htm')],
        'mlp_cai' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Calcium - ionized (adults)', 'https://medlineplus.gov/ency/article/003486.htm')],
        'mlp_abg' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Arterial blood gas (ABG) test, PaO2 at sea level', 'https://medlineplus.gov/lab-tests/arterial-blood-gas-abg-test/')],
        'mlp_retic' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Reticulocyte count (healthy adults who are not anaemic)', 'https://medlineplus.gov/ency/article/003637.htm')],
        'mlp_csf' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('CSF analysis, CSF total protein and CSF glucose (adults)', 'https://medlineplus.gov/ency/article/003369.htm').' Related: https://medlineplus.gov/ency/article/003628.htm, https://medlineplus.gov/ency/article/003633.htm.'],
        'mlp_crcl' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Creatinine clearance test (male and female values; the page notes values fall with age)', 'https://medlineplus.gov/ency/article/003611.htm')],
        'mlp_urine24' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('24-hour urine sodium, potassium, chloride, uric acid and calcium (intake dependent: sodium https://medlineplus.gov/ency/article/003599.htm, potassium /003600.htm, chloride /003601.htm, calcium /003603.htm, uric acid /003616.htm)', 'https://medlineplus.gov/ency/article/003599.htm')],
        'mlp_uosm' => ['type' => 'textbook', 'year' => null, 'citation' => $mlp('Osmolality urine test, random specimen', 'https://medlineplus.gov/ency/article/003609.htm')],
        'ods_vitd' => ['type' => 'textbook', 'year' => null, 'citation' => "US National Institutes of Health, Office of Dietary Supplements: Vitamin D fact sheet for health professionals, serum 25(OH)D table (Food and Nutrition Board cut-offs: below 30 nmol/L = 12 ng/mL deficient, 30 to below 50 nmol/L inadequate, 50 nmol/L = 20 ng/mL and above adequate for bone and general health in healthy people). https://ods.od.nih.gov/factsheets/vitaminD/healthprofessional/. Lower limit only; the fact sheet states optimal levels are not established and the Endocrine Society takes a different position; above 50 ng/mL adverse effects are reported. Looked up {$fetched}. Pathologist to verify."],
        'ncep_atp3_ldl' => ['type' => 'textbook', 'year' => 2001, 'citation' => "NCEP Adult Treatment Panel III (2001) LDL cholesterol classification (NHLBI At-a-glance, archived copy): below 100 mg/dL optimal, 100-129 near optimal, 130-159 borderline high, 160-189 high, 190 and above very high. https://webarchive.library.unt.edu/eot2008/20080917120629/http:/www.nhlbi.nih.gov/guidelines/cholesterol/atglance.htm. A treatment-target classification for adults, not a population interval; upper limit only, same basis as the total and non-HDL cholesterol limits already in the catalog. Looked up {$fetched}. Pathologist to verify."],
        'who_ferritin_2020' => ['type' => 'who', 'year' => 2020, 'citation' => "WHO guideline on use of ferritin concentrations to assess iron status in individuals and populations (2020): iron deficiency in apparently healthy people is serum ferritin below 12 ug/L (children under 5 years) and below 15 ug/L (5 years and older, same cut-off for adults); higher cut-offs apply with infection or inflammation (30 ug/L children, 70 ug/L adults) and are NOT encoded here. https://apps.who.int/iris/bitstream/handle/10665/331505/9789240000124-eng.pdf and https://www.who.int/tools/elena/interventions/ferritin-concentrations. Lower limit only; deficiency cut-off, not a normal interval, and assay calibration to the WHO ferritin standard is assumed. Looked up {$fetched}. Pathologist to verify."],
    ],

    'ranges' => [
        'BIL.DBIL' => [['A 18y- - 0.3', 'mlp_bilirubin']],
        'DBIL.DBIL' => [['A 18y- - 0.3', 'mlp_bilirubin']],
        'IBIL.DBIL' => [['A 18y- - 0.3', 'mlp_bilirubin']],
        'LFT.DBIL' => [['A 18y- - 0.3', 'mlp_bilirubin']],
        'BUN.BUN' => [['A 18y- 6 20', 'mlp_bun']],
        'RFT.BUN' => [['A 18y- 6 20', 'mlp_bun']],
        'UREA-CREAT.BUN' => [['A 18y- 6 20', 'mlp_bun']],
        'FIBRINO.FIBRINO' => [['A 18y- 200 400', 'mlp_fibrinogen']],
        'CAI.CAI' => [['A 18y- 1.20 1.40', 'mlp_cai']],
        'ABG.ABGCAI' => [['A 18y- 1.20 1.40', 'mlp_cai']],
        'ABG.PO2' => [['A 18y- 75 100', 'mlp_abg']],
        'RETIC.RETP' => [['A 18y- 0.77 2.26', 'mlp_retic']],
        'CS-CSF.CSF-PRO' => [['A 18y- 15 60', 'mlp_csf']],
        'CSF-PRO.CSF-PRO' => [['A 18y- 15 60', 'mlp_csf']],
        'CSF-GLR.GLR-C' => [['A 18y- 50 80', 'mlp_csf']],
        'CSF-CHL.CSF-CHL' => [['A 18y- 115 130', 'mlp_csf']],
        'U24CREAT.CRCL' => [['M 18y- 97 137', 'mlp_crcl'], ['F 18y- 88 128', 'mlp_crcl']],
        'U24ELEC.U24-NA' => [['A 18y- 40 220', 'mlp_urine24']],
        'U24ELEC.U24-K' => [['A 18y- 25 125', 'mlp_urine24']],
        'U24ELEC.U24-CL' => [['A 18y- 110 250', 'mlp_urine24']],
        'U24CA.U24-UA' => [['A 18y- 250 750', 'mlp_urine24']],
        'U24CA.U24-CA' => [['A 18y- 100 250', 'mlp_urine24']],
        'UROSM.UROSM' => [['A 18y- 50 1200', 'mlp_uosm']],
        'VITD.VITD' => [['A 0d- 20 -', 'ods_vitd']],
        'LDL.LDL' => [['A 18y- - 100', 'ncep_atp3_ldl']],
        'LIPID.LDL' => [['A 18y- - 100', 'ncep_atp3_ldl']],
        'FERR.FERR' => [['A 28d-5y 12 -', 'who_ferritin_2020'], ['A 5y- 15 -', 'who_ferritin_2020']],
    ],
];
