<?php

require_once __DIR__.'/_dsl.php';

$PN = ['Negative', '!Positive'];

return [
    T('GBSSCR', 'Group B Streptococcus (GBS) Screening Culture', 'MICRO-CS', 'SWB', 'SWT', 72, [O('GBS-R', 'Group B Streptococcus', ['Not isolated', '!Group B Streptococcus isolated'], 'Not isolated'), X('GBS-C', 'Comment / Susceptibility (clindamycin if penicillin-allergic)')],
        ['alias' => ['Group B Strep', 'GBS (Group-B Streptococcus) screening', 'GBS screen', 'Group B strep swab'], 'gap' => ['GGBSS'], 'method' => 'Selective enrichment broth culture', 'prep' => 'Antenatal screen at 36-37 weeks: one swab of the lower vagina and rectum (same swab), transport medium.']),
    T('ISOLATEID', 'Isolate Identification and Susceptibility (Referred Culture)', 'MICRO-CS', 'ISO', 'ISP', 72, [X('ISO-ORG', 'Organism Identified'), X('ISO-AST', 'Antimicrobial Susceptibility'), X('ISO-C', 'Comment')],
        ['alias' => ['Micro ID', 'Bacterial/Fungal isolate for identification (ID)', 'Isolate ID'], 'gap' => ['MID'], 'method' => 'MALDI-TOF / biochemical identification', 'prep' => 'Pure subculture on a slant or plate, transported at room temperature with the originating specimen type recorded.']),
    T('PUSRE', 'Pus Routine Examination (Macroscopy and Gram Smear)', 'MICRO-STAIN', 'PUS', 'SCN', 6, [O('PUS-APP', 'Appearance', ['Purulent', '!Serous', '!Blood-stained', '!Foul smelling', 'Scanty']), X('PUS-CELL', 'Pus Cells'), X('PUS-GRAM', 'Gram Stain / Organisms'), X('PUS-C', 'Comment')],
        ['alias' => ['Pus Routine Examination', 'Pus R/E', 'Pus DR'], 'gap' => ['PUSR'], 'method' => 'Macroscopy + Gram stain']),
    T('SPUTRE', 'Sputum Routine Examination (Macroscopy and Gram Smear)', 'MICRO-STAIN', 'SPT', 'SPC', 6, [
        O('SPR-APP', 'Appearance', ['Mucoid', '!Mucopurulent', '!Purulent', '!Blood-stained', '!Salivary (unsuitable)']), X('SPR-CELL', 'Pus Cells / Epithelial Cells per low-power field'), X('SPR-GRAM', 'Gram Stain / Organisms'), X('SPR-C', 'Comment'),
    ], ['alias' => ['Sputum for D/R', 'Sputum Routine Examination', 'Sputum R/E', 'Sputum DR'], 'gap' => ['SPG'], 'method' => 'Macroscopy + Gram stain', 'prep' => 'Early-morning deep-cough specimen after rinsing the mouth; reject salivary samples.']),
    T('GIEMSASM', 'Giemsa Stain (Smear, Specimen Specified)', 'MICRO-STAIN', 'SLD', 'SLD', 6, [X('GIE-SP', 'Specimen / Site'), X('GIE-R', 'Findings')],
        ['alias' => ['Giemsa Stain', 'Giemsa smear'], 'gap' => ['GIESTA'], 'method' => 'Giemsa stain microscopy', 'prep' => 'Used for blood and tissue parasites, Pneumocystis, Histoplasma and Leishmania when the specimen is named by the clinician.']),
    T('NAEGLERIA', 'Naegleria fowleri Examination (CSF Wet Mount / Smear)', 'MICRO-STAIN', 'CSF', 'SCN', 2, [O('NAE-R', 'Motile Amoebae (wet mount)', ['Not seen', '!Seen']), X('NAE-C', 'Comment')],
        ['alias' => ['Naegleria (CSF)', 'Primary amoebic meningoencephalitis', 'PAM CSF'], 'gap' => ['CSF-NAEG'], 'method' => 'Warm wet mount microscopy', 'prep' => 'Emergency test: fresh CSF at body or room temperature, never refrigerated; examine within 15-30 minutes.']),
    Q('RSVAG', 'RSV Rapid Antigen (Nasopharyngeal Swab)', 'MICRO-STAIN', 'NPS', 'VTM', 4, $PN, 'Negative', ['alias' => ['RSV', 'RSV antigen', 'Respiratory syncytial virus antigen'], 'method' => 'Immunochromatography', 'prep' => 'Best in infants under 2 years; a negative rapid test does not exclude RSV (confirm by PCR panel).']),
    T('STCRYPTO', 'Stool for Cryptosporidium / Cyclospora / Isospora (Modified Acid-Fast Stain)', 'MICRO-STAIN', 'STL', 'STC', 24, [O('CRY-R', 'Coccidian Oocysts', ['Not seen', '!Cryptosporidium oocysts seen', '!Cyclospora oocysts seen', '!Cystoisospora (Isospora) oocysts seen']), X('CRY-C', 'Comment')],
        ['alias' => ['Stool for Cryptosporidium Screening', 'Partial Acid Fast Stain', 'Isospora (Stool)', 'Modified ZN stool'], 'method' => 'Modified acid-fast stain microscopy', 'prep' => 'Fresh stool, three samples on alternate days improve yield; routine ova and parasite concentration does not detect these organisms.']),
    // ---- environmental / water
    S('WATARS', 'Water - Arsenic', 'MICRO-ENV', 'WATER', 'WTC', 120, 'ug/L', 1, ['A 0d- - 10'], ['alias' => ['Water Arsenic'], 'gap' => ['WAR'], 'out' => true, 'prep' => 'Clean acid-washed plastic bottle rinsed with the sample (NOT the sodium-thiosulphate bacteriology bottle); do not acidify unless the lab instructs. The limit printed is the WHO guideline value (10 ug/L); the Pakistan national drinking-water standard is 50 ug/L: the report must name the standard used.']),
    T('WATCHEM', 'Water - Chemical Analysis (Drinking Water)', 'MICRO-ENV', 'WATER', 'WTC', 120, [X('WCH-R', 'Parameters Tested and Results'), X('WCH-C', 'Comment against the applicable drinking-water standard')],
        ['alias' => ['Water Chemical Analysis', 'Drinking water chemical analysis'], 'gap' => ['WCH'], 'out' => true, 'prep' => 'At least 1-2 litres in a clean plastic bottle, filled to overflowing; state the source (tap, bore, filter).']),
    T('WATCULT', 'Water - Bacteriological Examination (Coliforms / E. coli)', 'MICRO-ENV', 'WATER', 'WTB', 72, [
        O('WC-COLI', 'Total Coliforms (per 100 mL)', ['Not detected', '!Detected'], 'Not detected'), O('WC-ECOLI', 'E. coli / Thermotolerant Coliforms (per 100 mL)', ['Not detected', '!Detected'], 'Not detected'), X('WC-TVC', 'Total Viable Count (CFU/mL)'), X('WC-C', 'Comment'),
    ], ['alias' => ['Water Culture', 'Water bacteriology', 'Drinking water culture'], 'gap' => ['WC'], 'method' => 'Membrane filtration / MPN', 'prep' => 'Sterile bottle with thiosulphate if chlorinated; transport cold and test within 6 hours.']),
];
