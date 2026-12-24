<?php

// Batch E of web-sourced numeric ranges: immunology / serology cut-offs, vitamins and minerals, therapeutic and toxic levels, heavy metals, one water standard.
// Same consumer and rules as sourced_ranges.php (merged by TestCatalogSeeder::loadSourced; a TEST.PARAM key may appear in only one batch file).
//
// METHOD (consensus ranges, docs/research/ranges-batch-e.md): an interval is shipped only when at least two independent public sources, seen in the
// 2026-12-20 session (WebSearch result text quoting each page; the publishers' hosts were not directly fetchable), give the same numbers (equal or
// within rounding). Where a further source differs, it is named in the citation. Nothing comes from memory, a competitor lab or a unit conversion.
// Immunoassay cut-offs are decision limits and vary by kit: the lab must use its kit insert. Every row stays needs_review / unverified.

$fetchedE = '2026-12-20';
$tail = 'Typical interval; varies by method and population; each lab must verify with its own method/insert. Pathologist to verify.';
$kit = ' Cut-off varies by kit/manufacturer; use the kit insert.';
$mk = fn (string $what, string $urls, string $note = '', string $type = 'textbook') => ['type' => $type, 'year' => null,
    'citation' => "Consensus of public reference sources (read as WebSearch result text quoting each page, looked up {$fetchedE}): {$what}. Sources: {$urls}.".($note === '' ? '' : " {$note}")." {$tail}"];

return [
    'sources' => [
        'e_aso' => $mk('ASO titre, adult decision limit below 200 IU/mL (University of Michigan MLabs 0-199 IU/mL; South Tees NHS pathology below 200 IU/mL)', 'https://mlabs.umich.edu/tests/streptolysin-o-antibody ; https://www.southtees.nhs.uk/services/pathology/tests/streptolysin-o-titre/', 'Some laboratories and nephelometric methods use higher adult limits (Children\'s Minnesota up to 530 IU/mL).'.$kit),
        'e_rf' => $mk('Rheumatoid factor quantitative, below 14 IU/mL (Labcorp below 14.0 IU/mL latex immunoturbidimetry; University of Florida Pathology Labs 14 IU/mL or less)', 'https://www.labcorp.com/tests/006502/rheumatoid-arthritis-ra-factor ; https://pathlabs.ufl.edu/tests/test-directory-r/rheumatoid-factor-quantitative/', 'Mayo Clinic Laboratories uses below 15 IU/mL; some UK laboratories use below 20 or 30 IU/mL.'.$kit),
        'e_ccp' => $mk('Anti-CCP, negative below 20 units (Mayo Clinic Laboratories below 20.0 U negative; Hospital for Special Surgery below 20 units)', 'https://www.mayocliniclabs.com/test-catalog/overview/84182 ; https://www.hss.edu/health-library/conditions-and-treatments/understanding-rheumatoid-arthritis-lab-tests-results', 'Decision limit: 20-39.9 weak positive, 40-59.9 positive, 60 and above strong positive in the Mayo scheme.'.$kit),
        'e_hbsag' => $mk('HBsAg chemiluminescent index, below 1.0 S/CO non-reactive (Wantai CMIA study in Scientific Reports: cutoff index below 1.0 non-reactive; University of Washington DLMP test guide for the ARCHITECT HBsAg assay: below 1.00 non-reactive)', 'https://www.nature.com/articles/s41598-024-51910-1 ; https://dlmp.uw.edu/test-guide/view/HBSAG', 'Decision limit, not a population interval. The Elecsys HBsAg II assay uses 0.90 (US FDA labelling https://fda.gov/media/176681/download).'.$kit),
        'e_cu' => $mk('Serum copper, adult male 70-140 and female 80-155 ug/dL (ARUP Laboratories 70.0-140.0 male and 80.0-155.0 female for 19 y and over; Davis Lab and Diagnostic Tests 71-141 male and 80-155 female)', 'https://ltd.aruplab.com/api/ltd/hotline/0020096/1 ; https://nursing.unboundmedicine.com/nursingcentral/view/Davis-Lab-and-Diagnostic-Tests/425223/1/Copper', 'Mayo Clinic Laboratories lists 73-129 male and 77-206 female; University of Michigan 0.7-1.4 male and 0.7-1.6 female (mcg/dL as printed). Values rise in older adults and pregnancy.'),
        'e_se' => $mk('Serum selenium, adult 110-165 ug/L (Mayo Clinic Laboratories 110-165 mcg/L for 18 y and over; University of Iowa Hospitals pathology handbook 110-165 mcg/L)', 'https://www.mayocliniclabs.com/test-catalog/overview/9765/selenium-serum ; https://www.healthcare.uiowa.edu/path_handbook/handbook/test1700.html', 'Paediatric intervals are lower and are not shipped.'),
        'e_vita' => $mk('Serum vitamin A (retinol), adult 32.5-78.0 ug/dL (Mayo Clinic Laboratories and University of Michigan MLabs, 18 y and over, fasting specimen)', 'https://www.mayocliniclabs.com/test-catalog/overview/42357/vitamin-a-serum ; https://mlabs.umich.edu/tests/vitamin', 'Quest Diagnostics lists 38-98 ug/dL and Labcorp uses age bands (20-39 y 18.9-57.3), so the interval is assay-dependent. The University of Michigan test is sent to the Mayo laboratory, so those two are not fully independent.'),
        'e_vitc' => $mk('Plasma vitamin C (ascorbic acid), adult 0.4-2.0 mg/dL (Mayo Clinic Laboratories, University of Michigan MLabs and Labcorp all list 0.4-2.0 mg/dL, fasting specimen)', 'https://www.mayocliniclabs.com/test-catalog/overview/42362/ascorbic-acid-vitamin-c-plasma ; https://mlabs.umich.edu/tests/vitamin-c-plasma ; https://www.labcorp.com/tests/001805/vitamin-c', 'Mayo reads 0.2 to below 0.4 mg/dL as a moderate risk of deficiency and above 3.0 mg/dL as excess intake.'),
        'e_vitb1' => $mk('Whole-blood vitamin B1 (thiamine), 70-180 nmol/L (University of Iowa Hospitals pathology handbook; University of Michigan MLabs thiamine pyrophosphate, whole blood)', 'https://www.healthcare.uiowa.edu/Path_Handbook/handbook/test1951.html ; https://mlabs.umich.edu/tests/tdp-thiamine-vitamin-b1-whole-blood', 'Labcorp and an NHS Rotherham guide quote the wider 66.5-200.0 nmol/L (Chromsystems method). Whole blood is the preferred specimen; plasma thiamine reflects recent intake only.'),
        'e_trf' => $mk('Serum transferrin, adult 200-360 mg/dL (Mayo Clinic Laboratories 200-360 mg/dL; NBME laboratory reference values 200-360 mg/dL = 2.0-3.6 g/L)', 'https://www.mayocliniclabs.com/test-notifications/attachment.php?id=81678 ; https://nbme.org/sites/default/files/2024-12/Laboratory_Reference_Values.pdf', 'Other laboratories differ: University of Michigan 168-348, Children\'s Minnesota 174-382, Labcorp men 177-329 and women 192-364 mg/dL.'),
        'e_paracet' => $mk('Serum paracetamol (acetaminophen), usual therapeutic concentration 10-30 ug/mL (University of Michigan MLabs, Mayo Clinic Laboratories and Labcorp all list 10-30 mcg/mL)', 'https://mlabs.umich.edu/tests/acetaminophen ; https://www.mayocliniclabs.com/test-catalog/overview/37030/acetaminophen-serum ; https://labcorp.com/tests/007740/acetaminophen', 'Therapeutic reference only, not a toxicity limit: poisoning is judged against the time-since-ingestion nomogram (Mayo toxic above 150 ug/mL at 4 h; the level falls with a longer half-life); the first sample is drawn 4 h or more after ingestion.'),
        'e_cohb' => $mk('Carboxyhaemoglobin, non-smoking adult up to 2% (Davis Lab and Diagnostic Tests nonsmokers up to 2%; Cedars-Sinai nonsmokers below 2%)', 'https://nursing.unboundmedicine.com/nursingcentral/view/Davis-Lab-and-Diagnostic-Tests/425492/0/Carbon_Monoxide ; https://www.cedars-sinai.org/health-topics/carbon-monoxide-blood', 'Non-smokers only: smokers run higher (Davis up to 10%). OHSU 0.5-1.5% and Mount Sinai below 1.5% are tighter.'),
        'e_cd' => $mk('Whole-blood cadmium, below 5 ug/L (Labcorp below 5.0 ug/L; University of Iowa Hospitals 0.0-5.0 ug/L; University of Michigan MLabs below 5 ng/mL = 5 ug/L)', 'https://www.labcorp.com/test-menu/21561/cadmium-whole-blood ; https://www.healthcare.uiowa.edu/path_handbook/handbook/test563.html ; https://mlabs.umich.edu/tests/cadmium-blood', 'Decision limit (5.0 ug/L is also the occupational benchmark Labcorp quotes). Non-smoking environmental values are far lower (Labcorp 0.3-1.2 ug/L).'),
        'e_hg' => $mk('Whole-blood mercury, up to 10 ug/L (ARUP Laboratories 10.0 ug/L or less; University of Iowa Hospitals 0.0-10.0 ug/L; Mayo Clinic Laboratories below 10 ng/mL = 10 ug/L)', 'https://ltd.aruplab.com/Tests/Pub/0099305 ; https://www.healthcare.uiowa.edu/path_handbook/handbook/test1298.html ; https://www.mayocliniclabs.com/test-catalog/overview/8618/mercury-blood', 'Labcorp lists 0.0-14.9 ug/L. Mayo notes dentists and similar workers may reach 15 ug/L and significant exposure is read above 50 ug/L (alkyl Hg) or 200 ug/L (Hg2+).'),
        'e_water_as' => $mk('Arsenic in drinking-water, WHO provisional guideline value 10 ug/L (WHO arsenic fact sheet; WHO Guidelines for drinking-water quality, table of chemical contaminants as reproduced on the NCBI Bookshelf)', 'https://www.who.int/news-room/fact-sheets/detail/arsenic ; https://www.ncbi.nlm.nih.gov/books/NBK535301/table/ch8.tab2', 'A guideline limit (provisional because of treatment performance and analytical achievability), not a reference interval; national standards may be higher.', 'who'),
    ],

    'ranges' => [
        'ASO.ASO' => [['A 18y- - 200', 'e_aso']],
        'RF.RF' => [['A 18y- - 14', 'e_rf']],
        'ANACCP.ANACCP' => [['A 0d- - 20', 'e_ccp']],
        'HBSAGC.HBSAGI' => [['A 0d- - 1', 'e_hbsag']],
        'CU.CU' => [['M 18y- 70 140', 'e_cu'], ['F 18y- 80 155', 'e_cu']],
        'SELEN.SELEN' => [['A 18y- 110 165', 'e_se']],
        'VITA.VITA' => [['A 18y- 32.5 78', 'e_vita']],
        'VITC.VITC' => [['A 18y- 0.4 2', 'e_vitc']],
        'VITB1.VITB1' => [['A 18y- 70 180', 'e_vitb1']],
        'TRF.TRF' => [['A 18y- 200 360', 'e_trf']],
        'PARACET.PARACET' => [['A 0d- 10 30', 'e_paracet']],
        'COHB.COHB' => [['A 18y- - 2', 'e_cohb']],
        'CADMIUM.CADMIUM' => [['A 18y- - 5', 'e_cd']],
        'MERCURY.MERCURY' => [['A 18y- - 10', 'e_hg']],
        'WATARS.WATARS' => [['A 0d- - 10', 'e_water_as']],
    ],
];
