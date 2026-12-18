<?php

require_once __DIR__.'/helpers.php';

$RN = ['Non-reactive', '!Reactive'];
$PN = ['Negative', '!Positive'];
$IMMM = 'CLIA / ECLIA';
// IgG immunity options (identical in every test/panel that carries the same parameter code - review A8).
// Immunity-screen IgG (rubella / VZV / measles / mumps): NEGATIVE = non-immune = the concerning result.
$IGG_IMMUNE = ['!Negative (non-immune)', 'Positive (immune)', '!Equivocal'];
// Past-exposure IgG (toxoplasma / CMV / HSV): positive = past exposure; IgM + IgG positive needs IgG avidity.
$IGG_PAST = ['Negative', 'Positive (past exposure)', '!Equivocal'];
$IGM = ['Negative', '!Equivocal', '!Positive'];
$IMM_NORMAL = 'Positive / immune (>= 10 IU/mL); negative = non-immune';
// paediatric immunoglobulin bands (mg/dL)
$IGA = ['A 1y-5y 20 190', 'A 5y-10y 30 250', 'A 10y-18y 50 340', 'A 18y- 70 400'];
$IGG = ['A 1y-5y 450 1300', 'A 5y-10y 600 1500', 'A 10y-18y 650 1600', 'A 18y- 700 1600'];
$IGMB = ['A 1y-10y 40 200', 'A 10y-18y 40 210', 'A 18y- 40 230'];

return [
    // ---- Hepatitis ----
    Q('HBSAG', 'HBsAg (Hepatitis B Surface Antigen) - Screening Card', 'IMM-HEP', 'SER', 'SST', 3, $RN, 'Non-reactive', ['alias' => ['Hepatitis B', 'HBsAg', 'HBV screening', 'Australia antigen', 'Hep B card'], 'method' => 'Immunochromatography (ICT)']),
    S('HBSAGQ', 'HBsAg Quantitative', 'IMM-HEP', 'SER', 'SST', 24, 'IU/mL', 2, ['A 0d- 0 0.05'], ['alias' => ['HBsAg titre'], 'method' => $IMMM, 'out' => true]),
    T('HBSAGC', 'HBsAg (CLIA / Confirmatory)', 'IMM-HEP', 'SER', 'SST', 6, [
        O('HBSAGR', 'HBsAg Result', $RN, 'Non-reactive'), N('HBSAGI', 'S/CO (Index)', 'S/CO', 2, ['A 0d- 0 0.9']),
    ], ['alias' => ['HBsAg ELISA', 'HBsAg CLIA', 'Hepatitis B surface antigen quantitative index'], 'method' => $IMMM]),
    Q('ANTIHCV', 'Anti-HCV (Hepatitis C Antibody) - Screening Card', 'IMM-HEP', 'SER', 'SST', 3, $RN, 'Non-reactive', ['alias' => ['HCV', 'Hepatitis C', 'Anti HCV', 'HCV Ab', 'Hep C card'], 'method' => 'Immunochromatography (ICT)']),
    T('ANTIHCVC', 'Anti-HCV (CLIA / ELISA)', 'IMM-HEP', 'SER', 'SST', 6, [
        O('HCVR', 'Anti-HCV Result', $RN, 'Non-reactive'), N('HCVI', 'S/CO (Index)', 'S/CO', 2, ['A 0d- 0 0.9']),
    ], ['alias' => ['Anti HCV ELISA', 'HCV CLIA'], 'method' => $IMMM]),
    T('HBVPROF', 'Hepatitis B Profile (HBsAg, Anti-HBs, HBeAg, Anti-HBe, Anti-HBc Total / IgM)', 'IMM-HEP', 'SER', 'SST', 24, [
        O('P-HBSAG', 'HBsAg', $RN, 'Non-reactive'), O('P-ANTIHBS', 'Anti-HBs', ['!Non-reactive (not immune)', 'Reactive (immune)'], 'Reactive (immune) - desired after vaccination or recovery'),
        O('P-HBEAG', 'HBeAg', $RN, 'Non-reactive'), O('P-ANTIHBE', 'Anti-HBe', $RN, 'Non-reactive'),
        O('P-ANTIHBC', 'Anti-HBc Total', $RN, 'Non-reactive'), O('P-HBCIGM', 'Anti-HBc IgM', $RN, 'Non-reactive'),
    ], ['alias' => ['HBV markers', 'Hepatitis B panel', 'Hepatitis B profile'], 'method' => $IMMM]),
    S('ANTIHBS', 'Anti-HBs (Hepatitis B Surface Antibody, Quantitative)', 'IMM-HEP', 'SER', 'SST', 8, 'mIU/mL', 1, ['A 0d- 10 - -'], ['alias' => ['HBs Ab', 'Hepatitis B immunity', 'Anti HBs titre', 'Post vaccination titre'], 'method' => $IMMM]),
    Q('HBEAG', 'HBeAg', 'IMM-HEP', 'SER', 'SST', 8, $RN, 'Non-reactive', ['method' => $IMMM]),
    Q('ANTIHBE', 'Anti-HBe', 'IMM-HEP', 'SER', 'SST', 8, $RN, 'Non-reactive', ['method' => $IMMM]),
    Q('ANTIHBC', 'Anti-HBc Total', 'IMM-HEP', 'SER', 'SST', 8, $RN, 'Non-reactive', ['method' => $IMMM, 'alias' => ['HBcAb', 'Core antibody']]),
    Q('HBCIGM', 'Anti-HBc IgM', 'IMM-HEP', 'SER', 'SST', 8, $RN, 'Non-reactive', ['method' => $IMMM, 'alias' => ['Acute hepatitis B']]),
    Q('HAVIGM', 'Hepatitis A Virus IgM (Anti-HAV IgM)', 'IMM-HEP', 'SER', 'SST', 8, $RN, 'Non-reactive', ['alias' => ['HAV IgM', 'Hepatitis A', 'HAV'], 'method' => $IMMM]),
    Q('HAVIGG', 'Hepatitis A Virus IgG / Total', 'IMM-HEP', 'SER', 'SST', 8, $RN, 'Non-reactive', ['alias' => ['HAV IgG'], 'method' => $IMMM]),
    Q('HEVIGM', 'Hepatitis E Virus IgM (Anti-HEV IgM)', 'IMM-HEP', 'SER', 'SST', 24, $RN, 'Non-reactive', ['alias' => ['HEV IgM', 'Hepatitis E', 'HEV'], 'method' => 'ELISA']),
    Q('HEVIGG', 'Hepatitis E Virus IgG', 'IMM-HEP', 'SER', 'SST', 24, $RN, 'Non-reactive', ['alias' => ['HEV IgG'], 'method' => 'ELISA']),
    Q('HDVAB', 'Hepatitis D (Delta) Total Antibody', 'IMM-HEP', 'SER', 'SST', 48, $RN, 'Non-reactive', ['alias' => ['HDV', 'Hepatitis D', 'Delta hepatitis'], 'out' => true]),
    T('HEPSCR', 'Hepatitis Screening (HBsAg + Anti-HCV)', 'IMM-HEP', 'SER', 'SST', 3, [O('HBSAG', 'HBsAg', $RN, 'Non-reactive'), O('ANTIHCV', 'Anti-HCV', $RN, 'Non-reactive')], ['alias' => ['Hepatitis B & C', 'HBV HCV screening', 'Hep B C screen']]),

    // ---- Viral ----
    Q('HIV', 'HIV I & II Screening (Rapid Card)', 'IMM-VIR', 'SER', 'SST', 3, $RN, 'Non-reactive', ['alias' => ['HIV', 'AIDS test', 'HIV card', 'Anti HIV', 'HIV 1/2'], 'method' => 'Immunochromatography (ICT)', 'prep' => 'Pre-test counselling and consent required. Reactive screening results must be confirmed.']),
    T('HIVC', 'HIV I & II Antibody / p24 Antigen (4th Generation, CLIA)', 'IMM-VIR', 'SER', 'SST', 8, [O('HIVR', 'HIV Ag/Ab Combo', $RN, 'Non-reactive'), N('HIVI', 'S/CO (Index)', 'S/CO', 2, ['A 0d- 0 0.9'])], ['alias' => ['HIV ELISA', 'HIV Ag/Ab', 'HIV combo', 'HIV 4th generation'], 'method' => $IMMM]),
    Q('HIVCONF', 'HIV Confirmatory (Line Immunoassay / Western Blot)', 'IMM-VIR', 'SER', 'SST', 120, ['Negative', '!Positive', '!Indeterminate'], 'Negative', ['out' => true, 'alias' => ['HIV western blot'], 'prep' => 'Western blot is no longer the preferred confirmatory step. Follow the national HIV testing algorithm (WHO: serial / parallel rapid assays, then an HIV-1/2 differentiation assay and/or nucleic acid test); an indeterminate result needs repeat testing and NAT.']),
    T('EBV', 'EBV Serology (VCA IgM / IgG, EBNA IgG)', 'IMM-VIR', 'SER', 'SST', 48, [O('VCAM', 'EBV VCA IgM', $PN, 'Negative'), O('VCAG', 'EBV VCA IgG', $PN, 'Negative'), O('EBNAG', 'EBV EBNA IgG', $PN, 'Negative')], ['alias' => ['Epstein Barr virus', 'Infectious mononucleosis'], 'out' => true]),
    Q('MONOSPOT', 'Infectious Mononucleosis Rapid (Monospot)', 'IMM-VIR', 'SER', 'SST', 4, $PN, 'Negative'),
    T('VZV', 'Varicella Zoster Virus (VZV) IgM / IgG', 'IMM-VIR', 'SER', 'SST', 48, [O('VZVM', 'VZV IgM', $PN, 'Negative'), O('VZVG', 'VZV IgG', $IGG_IMMUNE, $IMM_NORMAL)], ['alias' => ['Chickenpox serology', 'Chicken pox antibodies', 'Varicella'], 'out' => true]),
    T('MEASLES', 'Measles IgM / IgG', 'IMM-VIR', 'SER', 'SST', 48, [O('MEASM', 'Measles IgM', $PN, 'Negative'), O('MEASG', 'Measles IgG', $IGG_IMMUNE, $IMM_NORMAL)], ['alias' => ['Rubeola'], 'out' => true]),
    T('MUMPS', 'Mumps IgM / IgG', 'IMM-VIR', 'SER', 'SST', 48, [O('MUMPM', 'Mumps IgM', $PN, 'Negative'), O('MUMPG', 'Mumps IgG', $IGG_IMMUNE, $IMM_NORMAL)], ['out' => true]),
    Q('COVAG', 'COVID-19 Antigen (Rapid)', 'IMM-VIR', 'NPS', 'VTM', 2, ['Negative', '!Positive'], 'Negative', ['alias' => ['Covid rapid antigen', 'SARS-CoV-2 antigen']]),
    T('COVAB', 'SARS-CoV-2 Antibody (IgG / IgM)', 'IMM-VIR', 'SER', 'SST', 12, [O('COVM', 'SARS-CoV-2 IgM', $PN, 'Negative'), O('COVG', 'SARS-CoV-2 IgG', $PN, 'Negative')], ['alias' => ['Covid antibodies', 'Covid IgG IgM']]),

    // ---- Syphilis / STD ----
    Q('VDRL', 'VDRL / RPR (Syphilis Screening)', 'IMM-STD', 'SER', 'SST', 6, $RN, 'Non-reactive', ['alias' => ['VDRL', 'RPR', 'Syphilis', 'Syphilis screening'], 'method' => 'Flocculation (VDRL / RPR)']),
    T('VDRLT', 'VDRL / RPR Titre', 'IMM-STD', 'SER', 'SST', 8, [X('VDRLTITRE', 'Titre (1:)')], ['alias' => ['RPR titre']]),
    Q('TPHA', 'TPHA (Treponema pallidum Haemagglutination)', 'IMM-STD', 'SER', 'SST', 24, $RN, 'Non-reactive', ['alias' => ['TPHA', 'Syphilis confirmatory', 'TPPA'], 'method' => 'Haemagglutination']),
    Q('SYPHAB', 'Syphilis Total Antibody (Treponemal, Rapid / CLIA)', 'IMM-STD', 'SER', 'SST', 6, $RN, 'Non-reactive', ['alias' => ['Syphilis card', 'Treponemal antibody']]),
    T('CHLAMAB', 'Chlamydia trachomatis IgM / IgG', 'IMM-STD', 'SER', 'SST', 48, [O('CHLM', 'Chlamydia IgM', $PN, 'Negative'), O('CHLG', 'Chlamydia IgG', $PN, 'Negative')], ['out' => true]),
    T('HSV', 'Herpes Simplex Virus 1 & 2 IgM / IgG', 'IMM-STD', 'SER', 'SST', 48, [O('HSVM', 'HSV IgM', $PN, 'Negative'), O('HSVG', 'HSV IgG', $PN, 'Negative')], ['alias' => ['Herpes', 'HSV'], 'out' => true]),

    // ---- Fever / tropical ----
    T('WIDAL', 'Widal Test (Slide / Tube)', 'IMM-FEV', 'SER', 'SST', 6, [
        O('TO', 'Salmonella typhi "O" (TO)', ['Negative', '1:20', '1:40', '!1:80', '!1:160', '!1:320', '!1:640', '!1:1280'], 'Lab-established baseline titre (no universal cut-off; endemic-area dependent)'),
        O('TH', 'Salmonella typhi "H" (TH)', ['Negative', '1:20', '1:40', '!1:80', '!1:160', '!1:320', '!1:640', '!1:1280'], 'Lab-established baseline titre (no universal cut-off; endemic-area dependent)'),
        O('AH', 'Salmonella paratyphi "AH"', ['Negative', '1:20', '1:40', '!1:80', '!1:160', '!1:320', '!1:640', '!1:1280'], 'Lab-established baseline titre (no universal cut-off; endemic-area dependent)'),
        O('BH', 'Salmonella paratyphi "BH"', ['Negative', '1:20', '1:40', '!1:80', '!1:160', '!1:320', '!1:640', '!1:1280'], 'Lab-established baseline titre (no universal cut-off; endemic-area dependent)'),
    ], ['alias' => ['Widal', 'Typhoid test', 'Typhoid Widal', 'Enteric fever serology'], 'method' => 'Agglutination', 'prep' => 'Interpret on paired samples 7-10 days apart (a four-fold rise); a single titre has poor specificity and the cut-off must be the laboratory\'s own baseline for the local population. Blood culture is the diagnostic test.']),
    T('TYPHIDOT', 'Typhidot IgM / IgG', 'IMM-FEV', 'SER', 'SST', 6, [O('TYPM', 'Typhidot IgM', $PN, 'Negative'), O('TYPG', 'Typhidot IgG', $PN, 'Negative')], ['alias' => ['Typhidot', 'Typhoid IgM', 'Typhoid IgG', 'Salmonella IgM'], 'method' => 'Immunochromatography / dot-EIA']),
    Q('TUBEX', 'Typhoid IgM Antibody (Rapid)', 'IMM-FEV', 'SER', 'SST', 24, ['Negative', '!Borderline', '!Positive'], 'Negative', ['out' => true, 'alias' => ['Tubex', 'Tubex TF', 'Typhoid IgM Tubex'], 'prep' => 'Outsourced rapid typhoid IgM test: report time includes transport. A positive result needs clinical correlation; blood culture remains the diagnostic test.']),
    Q('DENNS1', 'Dengue NS1 Antigen', 'IMM-FEV', 'SER', 'SST', 4, $PN, 'Negative', ['alias' => ['Dengue NS1', 'Dengue antigen', 'Dengue fever test', 'NS1 Ag'], 'method' => 'Immunochromatography / ELISA', 'prep' => 'Most sensitive in the first 1-5 days of fever.']),
    T('DENGUE', 'Dengue IgM / IgG', 'IMM-FEV', 'SER', 'SST', 6, [O('DENM', 'Dengue IgM', $PN, 'Negative'), O('DENG', 'Dengue IgG', $PN, 'Negative')], ['alias' => ['Dengue antibodies', 'Dengue serology', 'Dengue IgM IgG'], 'method' => 'Immunochromatography / ELISA']),
    T('DENGUEC', 'Dengue Combo (NS1 + IgM + IgG)', 'IMM-FEV', 'SER', 'SST', 6, [O('DCNS1', 'Dengue NS1 Antigen', $PN, 'Negative'), O('DCIGM', 'Dengue IgM', $PN, 'Negative'), O('DCIGG', 'Dengue IgG', $PN, 'Negative')], ['alias' => ['Dengue profile', 'Dengue panel']]),
    Q('CHIKV', 'Chikungunya IgM', 'IMM-FEV', 'SER', 'SST', 24, $PN, 'Negative', ['alias' => ['Chikungunya', 'CHIKV IgM'], 'out' => true]),
    Q('LEPTO', 'Leptospira IgM', 'IMM-FEV', 'SER', 'SST', 24, $PN, 'Negative', ['out' => true]),
    Q('BRUCELLA', 'Brucella Antibody (Rose Bengal / Agglutination)', 'IMM-FEV', 'SER', 'SST', 8, ['Negative', '!Positive'], 'Negative', ['alias' => ['Brucella', 'Brucellosis', 'Malta fever']]),
    Q('SCRUB', 'Scrub Typhus / Rickettsia IgM', 'IMM-FEV', 'SER', 'SST', 48, $PN, 'Negative', ['out' => true, 'alias' => ['Weil Felix']]),
    Q('QUANTI', 'QuantiFERON-TB Gold (IGRA)', 'IMM-FEV', 'WB', 'QFT', 96, ['Negative', '!Positive', '!Indeterminate'], 'Negative', ['alias' => ['TB gold', 'Quantiferon', 'QFT-Plus'], 'out' => true, 'method' => 'ELISA / CLIA interferon-gamma release assay', 'prep' => 'Not interchangeable with T-SPOT.TB (TSPOTTB). Collect into the dedicated QuantiFERON tube set (Nil / TB1 / TB2 / Mitogen), 1 mL each; mix by 10 inversions; incubate at 37 C within 16 hours.']),
    Q('MANTOUX', 'Mantoux / Tuberculin Skin Test (reading)', 'IMM-FEV', 'INV', null, 72, ['Negative', '!Positive'], 'Negative', ['alias' => ['TST', 'PPD', 'Mantoux'], 'prep' => 'In-vivo skin test: no specimen is collected. 0.1 mL tuberculin PPD is injected intradermally and the induration (not redness) is measured across the forearm at 48-72 hours. Positive cut-off by risk group (CDC / ATS): 5 mm or more in HIV, recent contacts, immunosuppressed or fibrotic chest film; 10 mm or more in other risk groups; 15 mm or more in people with no risk factor. The result must be read against the patient\'s risk group.']),

    // ---- Inflammation / rheumatology ----
    Q('CRP', 'C-Reactive Protein (CRP, Qualitative / Semi-quantitative)', 'IMM-INF', 'SER', 'SST', 3, ['Negative', '!Positive'], 'Negative (< 6 mg/L)', ['alias' => ['CRP', 'CRP latex', 'CRP qualitative'], 'method' => 'Latex agglutination', 'prep' => 'Card / latex result. For a numeric value order CRPQ (quantitative, mg/L).']),
    S('RF', 'Rheumatoid Factor (RF, Quantitative)', 'IMM-INF', 'SER', 'SST', 6, 'IU/mL', 0, ['A 0d- 0 14'], ['alias' => ['RA factor', 'RF', 'RA test', 'Rheumatoid arthritis factor'], 'method' => 'Immunoturbidimetry / Nephelometry']),
    Q('RFQL', 'Rheumatoid Factor (RF, Latex Qualitative)', 'IMM-INF', 'SER', 'SST', 3, ['Negative', '!Positive'], 'Negative', ['alias' => ['RA latex', 'RF latex'], 'method' => 'Latex agglutination']),
    S('ASO', 'ASO Titre (Anti-Streptolysin O, Quantitative)', 'IMM-INF', 'SER', 'SST', 6, 'IU/mL', 0, ['A 0d-5y 0 100', 'A 5y-18y 0 200', 'A 18y- 0 200'], ['alias' => ['ASOT', 'ASO', 'Anti streptolysin', 'ASO titer'], 'method' => 'Immunoturbidimetry / Latex']),
    Q('ASOQL', 'ASO (Latex Qualitative)', 'IMM-INF', 'SER', 'SST', 3, ['Negative', '!Positive'], 'Negative (< 200 IU/mL)', ['alias' => ['ASO latex']]),
    S('ANACCP', 'Anti-CCP (Cyclic Citrullinated Peptide Ab)', 'IMM-INF', 'SER', 'SST', 24, 'U/mL', 1, ['A 0d- 0 17'], ['alias' => ['CCP', 'Anti CCP', 'ACPA'], 'method' => $IMMM]),
    S('COMP3', 'Complement C3', 'IMM-INF', 'SER', 'SST', 24, 'mg/dL', 0, ['A 18y- 90 180']),
    S('COMP4', 'Complement C4', 'IMM-INF', 'SER', 'SST', 24, 'mg/dL', 0, ['A 18y- 10 40']),
    Q('CRYO', 'Cryoglobulins', 'IMM-INF', 'SER', 'SST', 96, ['Absent', '!Present'], 'Absent', ['out' => true]),

    // ---- Autoimmunity ----
    T('ANA', 'Antinuclear Antibodies (ANA, IFA / ELISA)', 'IMM-AUTO', 'SER', 'SST', 24, [
        O('ANAR', 'ANA', ['Negative', '!Positive'], 'Negative'), X('ANAT', 'Titre (1:)'), X('ANAP', 'Pattern'),
    ], ['alias' => ['ANA', 'Antinuclear factor', 'ANF', 'Lupus screen'], 'method' => 'Indirect immunofluorescence (HEp-2)']),
    S('DSDNA', 'Anti-dsDNA Antibody', 'IMM-AUTO', 'SER', 'SST', 24, 'IU/mL', 1, ['A 0d- 0 30'], ['alias' => ['Anti ds DNA', 'dsDNA', 'SLE test'], 'method' => 'ELISA / CLIA']),
    T('ENA', 'ENA Profile (Sm, RNP, SS-A/Ro, SS-B/La, Scl-70, Jo-1)', 'IMM-AUTO', 'SER', 'SST', 48, [
        O('SM', 'Anti-Sm', $PN, 'Negative'), O('RNP', 'Anti-RNP', $PN, 'Negative'), O('SSA', 'Anti-SS-A (Ro)', $PN, 'Negative'),
        O('SSB', 'Anti-SS-B (La)', $PN, 'Negative'), O('SCL70', 'Anti-Scl-70', $PN, 'Negative'), O('JO1', 'Anti-Jo-1', $PN, 'Negative'),
    ], ['alias' => ['ENA', 'Extractable nuclear antigens', 'ANA profile', 'Anti Ro La'], 'method' => 'Line immunoassay / ELISA', 'out' => true]),
    T('APLAB', 'Antiphospholipid Antibodies (Anticardiolipin IgG/IgM, B2GP1)', 'IMM-AUTO', 'SER', 'SST', 72, [
        N('ACLG', 'Anticardiolipin IgG', 'GPL', 1, ['A 0d- 0 20']), N('ACLM', 'Anticardiolipin IgM', 'MPL', 1, ['A 0d- 0 20']),
        N('B2GG', 'Anti-beta2 Glycoprotein I IgG', 'U/mL', 1, ['A 0d- 0 20']), N('B2GM', 'Anti-beta2 Glycoprotein I IgM', 'U/mL', 1, ['A 0d- 0 20']),
    ], ['alias' => ['APLA', 'Anticardiolipin', 'APS profile', 'Lupus anticoagulant antibodies'], 'out' => true]),
    T('ANCA', 'ANCA (c-ANCA / p-ANCA)', 'IMM-AUTO', 'SER', 'SST', 72, [O('CANCA', 'c-ANCA (PR3)', $PN, 'Negative'), O('PANCA', 'p-ANCA (MPO)', $PN, 'Negative')], ['out' => true, 'alias' => ['Vasculitis screen']]),
    S('AMA', 'Anti-Mitochondrial Antibody (AMA)', 'IMM-AUTO', 'SER', 'SST', 72, 'U/mL', 1, ['A 0d- 0 20'], ['out' => true, 'alias' => ['AMA', 'PBC antibody']]),
    Q('ASMA', 'Anti-Smooth Muscle Antibody (ASMA)', 'IMM-AUTO', 'SER', 'SST', 72, $PN, 'Negative', ['out' => true, 'alias' => ['ASMA', 'Autoimmune hepatitis marker']]),
    Q('LKM', 'Anti-LKM-1 Antibody', 'IMM-AUTO', 'SER', 'SST', 72, $PN, 'Negative', ['out' => true]),
    T('THYAB', 'Thyroid Antibodies (Anti-TPO, Anti-Thyroglobulin)', 'IMM-AUTO', 'SER', 'SST', 24, [N('ATPO', 'Anti-TPO', 'IU/mL', 1, ['A 0d- 0 35']), N('ATG', 'Anti-Thyroglobulin', 'IU/mL', 1, ['A 0d- 0 115'])], ['alias' => ['Thyroid antibodies', 'TPO TG antibodies', 'Hashimoto test', 'ATA'], 'method' => $IMMM]),
    S('ATPO', 'Anti-TPO (Thyroid Peroxidase Antibody)', 'IMM-AUTO', 'SER', 'SST', 24, 'IU/mL', 1, ['A 0d- 0 35'], ['alias' => ['TPO Ab', 'Anti TPO'], 'method' => $IMMM]),
    T('CELIAC', 'Celiac Disease Panel (tTG IgA / IgG, Total IgA)', 'IMM-GI', 'SER', 'SST', 48, [
        N('TTGA', 'Anti-tTG IgA', 'U/mL', 1, ['A 0d- 0 15']), N('TTGG', 'Anti-tTG IgG', 'U/mL', 1, ['A 0d- 0 15']), N('TIGA', 'Total IgA', 'mg/dL', 0, $IGA),
    ], ['alias' => ['Celiac', 'Coeliac', 'tTG', 'Gluten allergy test', 'Anti TTG'], 'prep' => 'Patient must be on a gluten-containing diet for valid results.', 'method' => 'ELISA / CLIA']),
    T('EMA', 'Anti-Endomysial / Anti-Gliadin (DGP) Antibodies', 'IMM-GI', 'SER', 'SST', 72, [O('EMAIGA', 'Anti-Endomysial IgA', $PN, 'Negative'), N('DGPIGA', 'Anti-DGP IgA', 'U/mL', 1, ['A 0d- 0 20']), N('DGPIGG', 'Anti-DGP IgG', 'U/mL', 1, ['A 0d- 0 20'])], ['out' => true]),
    Q('HPAG', 'H. pylori Stool Antigen', 'IMM-GI', 'STL', 'STC', 6, ['Negative', '!Positive'], 'Negative', ['alias' => ['H pylori stool', 'Helicobacter antigen', 'HP stool Ag', 'HPSA'], 'prep' => 'Stop PPIs 2 weeks and antibiotics 4 weeks before testing.']),
    Q('HPAB', 'H. pylori Antibody (IgG, Serum Card)', 'IMM-GI', 'SER', 'SST', 4, ['Negative', '!Positive'], 'Negative', ['alias' => ['H pylori IgG', 'HP antibody', 'H pylori card'], 'prep' => 'Serology shows exposure only - it is not a test of cure or eradication (use stool antigen or urea breath test 4 weeks after therapy).']),
    Q('HPIGA', 'H. pylori IgG / IgA (ELISA)', 'IMM-GI', 'SER', 'SST', 24, ['Negative', '!Positive'], 'Negative'),
    Q('UREABT', 'Urea Breath Test (H. pylori)', 'IMM-GI', 'BRTH', 'BRB', 24, ['Negative', '!Positive'], 'Negative', ['out' => true]),
    S('CALPRO', 'Faecal Calprotectin', 'IMM-GI', 'STL', 'STC', 48, 'ug/g', 0, ['A 0d- 0 50'], ['out' => true, 'alias' => ['Calprotectin', 'IBD marker'], 'prep' => 'Numeric result allows trend monitoring: < 50 normal, 50-200 borderline, > 200 raised (IBD activity).']),

    // ---- Allergy & immunoglobulins ----
    S('TIGE', 'Total IgE', 'IMM-ALL', 'SER', 'SST', 12, 'IU/mL', 1, ['A 0d-1y 0 15', 'A 1y-5y 0 60', 'A 5y-9y 0 90', 'A 9y-15y 0 200', 'A 15y- 0 100'], ['alias' => ['IgE', 'Total IgE', 'Allergy IgE'], 'method' => $IMMM]),
    T('IGPROF', 'Immunoglobulin Profile (IgG, IgA, IgM)', 'IMM-ALL', 'SER', 'SST', 24, [
        N('IGG', 'IgG', 'mg/dL', 0, $IGG), N('IGA', 'IgA', 'mg/dL', 0, $IGA), N('IGM', 'IgM', 'mg/dL', 0, $IGMB),
    ], ['alias' => ['IgG IgA IgM', 'Immunoglobulins', 'Quantitative immunoglobulins'], 'method' => 'Nephelometry']),
    T('ALLERGY-FOOD', 'Specific IgE - Food Allergy Panel', 'IMM-ALL', 'SER', 'SST', 72, [
        X('AF-EGG', 'Egg white IgE'), X('AF-MILK', 'Cow milk IgE'), X('AF-WHEAT', 'Wheat IgE'), X('AF-PEA', 'Peanut IgE'), X('AF-SOY', 'Soy IgE'), X('AF-FISH', 'Fish (Cod) IgE'), X('AF-SHR', 'Shrimp IgE'),
    ], ['alias' => ['Food allergy panel', 'Food intolerance'], 'out' => true]),
    T('ALLERGY-INH', 'Specific IgE - Inhalant Allergy Panel', 'IMM-ALL', 'SER', 'SST', 72, [
        X('AI-DUST', 'House dust mite IgE'), X('AI-POLL', 'Grass / tree pollen IgE'), X('AI-MOLD', 'Mould mix IgE'), X('AI-CAT', 'Cat dander IgE'), X('AI-DOG', 'Dog dander IgE'), X('AI-COCK', 'Cockroach IgE'),
    ], ['alias' => ['Inhalant allergy', 'Allergy panel', 'Allergy test', 'Dust allergy'], 'out' => true]),
    S('ECP', 'Eosinophil Cationic Protein (ECP)', 'IMM-ALL', 'SER', 'SST', 96, 'ug/L', 1, ['A 0d- 0 13.3'], ['out' => true]),

    // ---- TORCH ----
    T('TORCH', 'TORCH Panel (Toxoplasma, Rubella, CMV, HSV 1&2 IgM / IgG)', 'IMM-TORCH', 'SER', 'SST', 48, [
        H('TOXO', 'Toxoplasma gondii', [O('TOXM', 'Toxoplasma IgM', $IGM, 'Negative'), O('TOXG', 'Toxoplasma IgG', $IGG_PAST, 'Negative')]),
        H('RUB', 'Rubella', [O('RUBM', 'Rubella IgM', $IGM, 'Negative'), O('RUBG', 'Rubella IgG', $IGG_IMMUNE, $IMM_NORMAL)]),
        H('CMV', 'Cytomegalovirus', [O('CMVM', 'CMV IgM', $IGM, 'Negative'), O('CMVG', 'CMV IgG', $IGG_PAST, 'Negative')]),
        H('HSVP', 'Herpes simplex virus 1 & 2', [O('HSVPM', 'HSV 1/2 IgM', $IGM, 'Negative'), O('HSVPG', 'HSV 1/2 IgG', $IGG_PAST, 'Negative')]),
    ], ['alias' => ['TORCH', 'TORCH IgM', 'TORCH IgG', 'Pregnancy infections screen'], 'method' => $IMMM, 'prep' => 'IgM + IgG both positive: confirm with IgG avidity (low avidity = recent infection). Non-immune rubella IgG in a pregnant woman needs counselling / post-partum vaccination.']),
    T('TOXO', 'Toxoplasma IgM / IgG', 'IMM-TORCH', 'SER', 'SST', 24, [O('TOXM', 'Toxoplasma IgM', $IGM, 'Negative'), O('TOXG', 'Toxoplasma IgG', $IGG_PAST, 'Negative')], ['alias' => ['Toxoplasmosis', 'Toxo'], 'prep' => 'IgM + IgG both positive: confirm with IgG avidity.']),
    T('RUBELLA', 'Rubella IgM / IgG', 'IMM-TORCH', 'SER', 'SST', 24, [O('RUBM', 'Rubella IgM', $IGM, 'Negative'), O('RUBG', 'Rubella IgG', $IGG_IMMUNE, $IMM_NORMAL)], ['alias' => ['German measles', 'Rubella antibodies']]),
    T('CMVAB', 'Cytomegalovirus (CMV) IgM / IgG', 'IMM-TORCH', 'SER', 'SST', 24, [O('CMVM', 'CMV IgM', $IGM, 'Negative'), O('CMVG', 'CMV IgG', $IGG_PAST, 'Negative')], ['alias' => ['CMV'], 'prep' => 'IgM + IgG both positive: confirm with IgG avidity.']),
    S('RUBGQ', 'Rubella IgG (Quantitative)', 'IMM-TORCH', 'SER', 'SST', 24, 'IU/mL', 1, ['A 0d- 10 -'], ['alias' => ['Rubella immunity', 'Rubella titre']]),

    // ---- Added after domain review (section E) ----
    T('SFLC', 'Serum Free Light Chains (Kappa / Lambda)', 'IMM-AUTO', 'SER', 'SST', 72, [
        N('SFLC-K', 'Free Kappa Light Chain', 'mg/L', 1, ['A 18y- 3.3 19.4']), N('SFLC-L', 'Free Lambda Light Chain', 'mg/L', 1, ['A 18y- 5.7 26.3']),
        F('SFLC-R', 'Kappa / Lambda Ratio', null, 2, '[SFLC-K]/[SFLC-L]', ['A 18y- 0.26 1.65']),
    ], ['out' => true, 'alias' => ['FLC', 'Free light chains', 'Kappa lambda ratio', 'Myeloma free light chain'], 'method' => 'Nephelometry / turbidimetry', 'prep' => 'Ratio reference widens to 0.37-3.1 in renal impairment.']),
    T('IFES', 'Serum Immunofixation Electrophoresis', 'IMM-AUTO', 'SER', 'SST', 96, [X('IFES-R', 'Monoclonal Band (IgG / IgA / IgM / Kappa / Lambda)'), X('IFES-I', 'Interpretation')], ['out' => true, 'alias' => ['Serum IFE', 'Immunofixation', 'Serum immunofixation', 'Myeloma immunofixation']]),
    T('IFEU', 'Urine Immunofixation Electrophoresis', 'IMM-AUTO', 'URN', 'URC', 96, [X('IFEU-R', 'Monoclonal Light Chain (Kappa / Lambda)'), X('IFEU-I', 'Interpretation')], ['out' => true, 'alias' => ['Urine IFE', 'Urine immunofixation'], 'prep' => 'Concentrated early-morning or 24-hour urine.']),
    S('ANTIGBM', 'Anti-GBM (Glomerular Basement Membrane) Antibody', 'IMM-AUTO', 'SER', 'SST', 72, 'U/mL', 1, ['A 0d- 0 20'], ['out' => true, 'alias' => ['Anti GBM', 'Goodpasture antibody']]),
    T('MYOSITIS', 'Myositis Antibody Panel (Jo-1, Mi-2, PL-7, PL-12, SRP, PM-Scl)', 'IMM-AUTO', 'SER', 'SST', 96, [
        O('MY-JO1', 'Anti-Jo-1', $PN, 'Negative'), O('MY-MI2', 'Anti-Mi-2', $PN, 'Negative'), O('MY-PL7', 'Anti-PL-7', $PN, 'Negative'),
        O('MY-PL12', 'Anti-PL-12', $PN, 'Negative'), O('MY-SRP', 'Anti-SRP', $PN, 'Negative'), O('MY-PMSCL', 'Anti-PM-Scl', $PN, 'Negative'),
    ], ['out' => true, 'alias' => ['Myositis panel', 'Anti Jo-1', 'Dermatomyositis antibodies', 'Polymyositis antibodies'], 'method' => 'Line immunoassay']),
    T('ASCA', 'Anti-Saccharomyces cerevisiae Antibodies (ASCA IgA / IgG)', 'IMM-GI', 'SER', 'SST', 96, [N('ASCA-A', 'ASCA IgA', 'U/mL', 1, ['A 0d- 0 20']), N('ASCA-G', 'ASCA IgG', 'U/mL', 1, ['A 0d- 0 20'])], ['out' => true, 'alias' => ['ASCA', 'Crohn serology'], 'method' => 'ELISA']),
    Q('LEISHRK39', 'Leishmania rK39 Rapid Test (Kala-azar)', 'IMM-FEV', 'SER', 'SST', 4, ['Negative', '!Positive'], 'Negative', ['alias' => ['rK39', 'Kala azar test', 'Kala-azar serology', 'Leishmania antibody', 'Visceral leishmaniasis']]),
    Q('HYDATID', 'Hydatid (Echinococcus) IgG', 'IMM-FEV', 'SER', 'SST', 72, $RN, 'Non-reactive', ['out' => true, 'alias' => ['Echinococcus IgG', 'Hydatid cyst serology', 'Hydatid antibody']]),
    Q('EHISTIGG', 'Entamoeba histolytica IgG (Amoebiasis Serology)', 'IMM-FEV', 'SER', 'SST', 48, $RN, 'Non-reactive', ['out' => true, 'alias' => ['Amoebiasis serology', 'Amoebic liver abscess serology', 'E histolytica antibody']]),
    Q('MYCOIGM', 'Mycoplasma pneumoniae IgM', 'IMM-FEV', 'SER', 'SST', 48, $PN, 'Negative', ['out' => true, 'alias' => ['Mycoplasma IgM', 'Atypical pneumonia serology']]),
    T('PERTUSSIS', 'Bordetella pertussis IgM / IgG', 'IMM-FEV', 'SER', 'SST', 72, [O('PERT-M', 'Pertussis IgM', $PN, 'Negative'), O('PERT-G', 'Pertussis IgG', $PN, 'Negative')], ['out' => true, 'alias' => ['Whooping cough serology', 'Pertussis antibodies']]),
    S('TETAB', 'Tetanus Antitoxin IgG (Vaccine Titre)', 'IMM-INF', 'SER', 'SST', 96, 'IU/mL', 2, ['A 0d- 0.1 -'], ['out' => true, 'alias' => ['Tetanus titre', 'Tetanus antibody', 'Tetanus immunity'], 'prep' => '>= 0.1 IU/mL is protective; >= 1.0 long-term protection.']),
    S('DIPHAB', 'Diphtheria Antitoxin IgG (Vaccine Titre)', 'IMM-INF', 'SER', 'SST', 96, 'IU/mL', 2, ['A 0d- 0.1 -'], ['out' => true, 'alias' => ['Diphtheria titre', 'Diphtheria antibody', 'Diphtheria immunity'], 'prep' => '>= 0.1 IU/mL is protective.']),
];
