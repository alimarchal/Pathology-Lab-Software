<?php

require_once __DIR__.'/helpers.php';

$neg = ['Negative', '!Trace', '!1+', '!2+', '!3+', '!4+'];
$sample24 = 'Collect all urine for exactly 24 hours: discard first morning void, collect every later void including the next morning first void. Keep cool; record total volume.';

return [
    T('URE', 'Urine Complete Examination (Urine R/E)', 'URS-URN', 'URN', 'URC', 3, [
        H('UR-PHYS', 'Physical Examination', [
            O('UR-COL', 'Colour', ['Pale yellow', 'Yellow', 'Dark yellow', '!Amber', '!Red', '!Brown', '!Orange', '!Colourless'], 'Pale yellow - Yellow'),
            O('UR-APP', 'Appearance', ['Clear', '!Slightly turbid', '!Turbid', '!Cloudy'], 'Clear'),
            N('UR-SG', 'Specific Gravity', null, 3, ['A 28d- 1.005 1.030']), N('UR-PH', 'pH', null, 1, ['A 28d- 4.5 8.0']),
        ]),
        H('UR-CHEM', 'Chemical Examination (Dipstick)', [
            O('UR-PRO', 'Protein', $neg, 'Negative'), O('UR-GLU', 'Glucose', $neg, 'Negative'), O('UR-KET', 'Ketones', $neg, 'Negative'),
            O('UR-BIL', 'Bilirubin', $neg, 'Negative'), O('UR-URO', 'Urobilinogen', ['Normal', '!Increased'], 'Normal'),
            O('UR-BLD', 'Blood (Occult)', $neg, 'Negative'), O('UR-NIT', 'Nitrite', ['Negative', '!Positive'], 'Negative'), O('UR-LEU', 'Leucocyte Esterase', $neg, 'Negative'),
        ]),
        H('UR-MIC', 'Microscopic Examination', [
            X('UR-PUS', 'Pus Cells (WBC)', ['A 28d- - - - -|0-5 /HPF']), X('UR-RBC', 'Red Blood Cells', ['A 28d- - - - -|0-2 /HPF']),
            X('UR-EPI', 'Epithelial Cells', ['A 28d- - - - -|Occasional / few']), X('UR-CAST', 'Casts', ['A 28d- - - - -|Nil']), X('UR-CRY', 'Crystals', ['A 28d- - - - -|Nil']),
            X('UR-BAC', 'Bacteria', ['A 28d- - - - -|Nil']), X('UR-YEA', 'Yeast / Fungal Elements', ['A 28d- - - - -|Nil']), X('UR-OTH', 'Others (Mucus / Spermatozoa / Trichomonas)'),
        ]),
    ], ['alias' => ['Urine R/E', 'Urine DR', 'Urine routine', 'Urine analysis', 'Urinalysis', 'Urine complete', 'Urine detail report', 'Urine RE', 'UCE'], 'method' => 'Dipstick (reflectance) + microscopy / automated urine analyser', 'prep' => 'Fresh midstream sample (first morning preferred); examine within 2 hours.']),
    Q('URS', 'Urine Sugar (Qualitative, Benedict / Dipstick)', 'URS-URN', 'URN', 'URC', 2, $neg, 'Negative', ['alias' => ['Urine glucose', 'Urine sugar']]),
    Q('URA', 'Urine Albumin / Protein (Qualitative)', 'URS-URN', 'URN', 'URC', 2, $neg, 'Negative', ['alias' => ['Urine protein', 'Urine albumin']]),
    Q('URK', 'Urine Ketones (Acetone)', 'URS-URN', 'URN', 'URC', 2, $neg, 'Negative', ['alias' => ['Urine acetone']]),
    Q('URBS', 'Urine Bile Salts & Bile Pigments', 'URS-URN', 'URN', 'URC', 4, ['Negative', '!Positive'], 'Negative', ['alias' => ['Bile pigment', 'Urine bilirubin']]),
    Q('BJP', 'Bence Jones Protein (Urine)', 'URS-URN', 'URN', 'URC', 24, ['Not detected', '!Detected'], 'Not detected', ['alias' => ['BJP', 'Bence Jones']]),
    Q('URRS', 'Urine Reducing Substances', 'URS-URN', 'URN', 'URC', 4, ['Negative', '!Positive'], 'Negative', ['alias' => ['Clinitest', 'Benedict']]),
    Q('URMYO', 'Urine Myoglobin', 'URS-URN', 'URN', 'URC', 24, ['Negative', '!Positive'], 'Negative', ['out' => true]),
    T('PCR-SPOT', 'Spot Urine Protein / Creatinine Ratio (PCR)', 'URS-URN', 'URN', 'URC', 6, [N('SPOT-PRO', 'Urine Protein', 'mg/dL', 1, []), N('SPOT-CRE', 'Urine Creatinine', 'mg/dL', 1, []), F('SPOT-PCR', 'Protein / Creatinine Ratio', 'mg/g', 0, '[SPOT-PRO]/[SPOT-CRE]*1000', ['A 28d- 0 150'])], ['alias' => ['UPCR', 'Urine PCR', 'Spot protein creatinine']]),
    T('URLYTES', 'Urine Electrolytes (Spot: Na, K, Cl)', 'URS-URN', 'URN', 'URC', 6, [N('U-NA', 'Urine Sodium', 'mmol/L', 0, []), N('U-K', 'Urine Potassium', 'mmol/L', 0, []), N('U-CL', 'Urine Chloride', 'mmol/L', 0, [])], ['alias' => ['Spot urine electrolytes']]),
    S('UROSM', 'Urine Osmolality', 'URS-URN', 'URN', 'URC', 6, 'mOsm/kg', 0, ['A 28d- 50 1200']),
    T('UCACR', 'Urine Calcium / Creatinine Ratio (Spot)', 'URS-URN', 'URN', 'URC', 12, [N('UCA', 'Urine Calcium', 'mg/dL', 1, []), N('UCRE', 'Urine Creatinine', 'mg/dL', 1, []), F('UCCR', 'Ca / Creatinine Ratio', null, 2, '[UCA]/[UCRE]', ['A 1y-18y 0 0.20'])], ['alias' => ['Spot urine calcium']]),

    // ---- Added after domain review (section E) ----
    S('UAMY', 'Urine Amylase (Spot)', 'URS-URN', 'URN', 'URC', 6, 'U/L', 0, ['A 28d- 0 450'], ['alias' => ['Urinary amylase', 'Urine diastase'], 'prep' => 'Interpret together with serum amylase and urine creatinine.']),
    S('UCREAT', 'Urine Creatinine (Spot)', 'URS-URN', 'URN', 'URC', 6, 'mg/dL', 1, ['A 28d- - - - -|Random spot - interpret as ratio to the analyte of interest'], ['alias' => ['Spot urine creatinine', 'Urinary creatinine']]),
    S('UURIC', 'Urine Uric Acid (Spot)', 'URS-URN', 'URN', 'URC', 12, 'mg/dL', 1, ['A 28d- - - - -|Random spot - use 24-hour collection (U24CA) for stone risk'], ['alias' => ['Spot urine uric acid']]),
    S('UUREA', 'Urine Urea (Spot)', 'URS-URN', 'URN', 'URC', 6, 'mg/dL', 0, ['A 28d- - - - -|Random spot - use 24-hour collection (U24UREA) for nitrogen balance'], ['alias' => ['Spot urine urea']]),

    // 24-hour urine
    T('U24PRO', '24-Hour Urine Protein', 'URS-24H', 'URN24', 'U24', 24, [N('U24-VOL', 'Total Volume', 'mL/24h', 0, ['A 18y- 800 2000']), N('U24-PRO', 'Protein (24 h)', 'mg/24h', 0, ['A 18y- 0 150'])], ['alias' => ['24 hr urine protein', '24h urine protein', 'Proteinuria 24 hour'], 'prep' => $sample24]),
    T('U24CREAT', '24-Hour Urine Creatinine & Creatinine Clearance', 'URS-24H', 'URN24', 'U24', 24, [
        N('U24-VOL', 'Total Volume', 'mL/24h', 0, ['A 18y- 800 2000']), N('U24-CRE', 'Urine Creatinine (24 h)', 'mg/24h', 0, ['M 18y- 800 2000', 'F 18y- 600 1800']),
        N('SCR', 'Serum Creatinine (paired)', 'mg/dL', 2, ['M 18y- 0.7 1.3', 'F 18y- 0.6 1.1']), F('CRCL', 'Creatinine Clearance', 'mL/min', 0, '[U24-CRE]/[SCR]/14.4', ['M 18y- 97 137', 'F 18y- 88 128']),
        N('BSA', 'Body Surface Area (optional)', 'm2', 2, []), F('CRCLN', 'Creatinine Clearance (normalised to 1.73 m2, needs BSA)', 'mL/min/1.73m2', 0, '[CRCL]*1.73/[BSA]', ['M 18y- 97 137', 'F 18y- 88 128']),
    ], ['alias' => ['Creatinine clearance', '24 hr urine creatinine', 'CrCl'], 'prep' => $sample24.' Draw a serum creatinine during the collection. CrCl (mL/min) = urine creatinine (mg/24h) / (serum creatinine (mg/dL) x 14.4); normalised result needs body surface area.']),
    T('U24ELEC', '24-Hour Urine Electrolytes (Na, K, Cl)', 'URS-24H', 'URN24', 'U24', 24, [
        N('U24-VOL', 'Total Volume', 'mL/24h', 0, ['A 18y- 800 2000']), N('U24-NA', 'Sodium (24 h)', 'mmol/24h', 0, ['A 18y- 40 220']), N('U24-K', 'Potassium (24 h)', 'mmol/24h', 0, ['A 18y- 25 125']), N('U24-CL', 'Chloride (24 h)', 'mmol/24h', 0, ['A 18y- 110 250']),
    ], ['alias' => ['24 hr urine electrolytes'], 'prep' => $sample24]),
    T('U24CA', '24-Hour Urine Calcium / Phosphate / Uric Acid / Oxalate / Citrate (Stone Profile)', 'URS-24H', 'URN24', 'U24', 48, [
        N('U24-VOL', 'Total Volume', 'mL/24h', 0, ['A 18y- 800 2000']), N('U24-CA', 'Calcium (24 h)', 'mg/24h', 0, ['M 18y- 0 300', 'F 18y- 0 250']), N('U24-PH', 'Phosphate (24 h)', 'mg/24h', 0, ['A 18y- 400 1300']),
        N('U24-UA', 'Uric Acid (24 h)', 'mg/24h', 0, ['M 18y- 250 750', 'F 18y- 250 750']), N('U24-OX', 'Oxalate (24 h)', 'mg/24h', 0, ['A 18y- 0 40']), N('U24-CIT', 'Citrate (24 h)', 'mg/24h', 0, ['M 18y- 320 1240', 'F 18y- 400 1200']),
        N('U24-MG', 'Magnesium (24 h)', 'mg/24h', 0, ['A 18y- 73 122']),
    ], ['alias' => ['Stone profile', 'Kidney stone urine', 'Urinary calcium oxalate'], 'prep' => $sample24.' Acid preservative (HCl) as per lab instructions.']),
    T('U24UREA', '24-Hour Urine Urea / Nitrogen', 'URS-24H', 'URN24', 'U24', 24, [N('U24-VOL', 'Total Volume', 'mL/24h', 0, ['A 18y- 800 2000']), N('U24-UREA', 'Urea (24 h)', 'mg/24h', 0, ['A 18y- 12000 20000'])], ['prep' => $sample24]),
    S('U24ALB', '24-Hour Urine Albumin (Microalbumin)', 'URS-24H', 'URN24', 'U24', 24, 'mg/24h', 1, ['A 18y- 0 30'], ['prep' => $sample24]),
    T('U24CORT', '24-Hour Urinary Free Cortisol', 'URS-24H', 'URN24', 'U24', 120, [N('U24C-VOL', 'Total Volume', 'mL/24h', 0, []), N('U24C', 'Urinary Free Cortisol', 'ug/24h', 1, ['A 18y- 3.5 45'])], ['out' => true, 'prep' => $sample24]),
    T('U24VMA', '24-Hour Urine VMA / Catecholamines / Metanephrines', 'URS-24H', 'URN24', 'U24', 120, [N('U24-VMA', 'VMA (24 h)', 'mg/24h', 1, ['A 18y- 0 6.8']), N('U24-MET', 'Total Metanephrines (24 h)', 'ug/24h', 0, ['A 18y- 0 1000'])], ['out' => true, 'prep' => $sample24.' Avoid caffeine, vanilla, bananas and certain drugs for 48 h; acid preservative required.']),
    S('U5HIAA', '24-Hour Urine 5-HIAA', 'URS-24H', 'URN24', 'U24', 120, 'mg/24h', 1, ['A 18y- 2 8'], ['out' => true, 'prep' => $sample24.' Avoid avocado, banana, walnuts, pineapple for 48 h.']),

    // Stool
    T('STRE', 'Stool Complete Examination (Stool R/E)', 'URS-STL', 'STL', 'STC', 4, [
        H('ST-PHYS', 'Macroscopic', [
            O('ST-COL', 'Colour', ['Brown', '!Black (melaena)', '!Red', '!Clay / pale', '!Green', '!Yellow'], 'Brown'),
            O('ST-CON', 'Consistency', ['Formed', 'Semi-formed', '!Loose', '!Watery', '!Hard'], 'Formed'),
            O('ST-MUC', 'Mucus', ['Absent', '!Present'], 'Absent'), O('ST-BLD', 'Blood', ['Absent', '!Present'], 'Absent'),
            N('ST-PH', 'pH', null, 1, ['A 365d- 6.0 7.5']),
        ]),
        H('ST-MIC', 'Microscopic', [
            X('ST-PUS', 'Pus Cells', ['A 0d- - - - -|0-2 /HPF']), X('ST-RBC', 'Red Blood Cells', ['A 0d- - - - -|Nil']), O('ST-OVA', 'Ova / Cysts / Parasites', ['Not seen', '!Seen'], 'Not seen'),
            X('ST-PAR', 'Parasite Identified'), X('ST-FAT', 'Fat Globules', ['A 0d- - - - -|Nil']), X('ST-UND', 'Undigested Food'), X('ST-BAC', 'Bacterial Flora'), X('ST-YEA', 'Yeast Cells'),
        ]),
    ], ['alias' => ['Stool R/E', 'Stool DR', 'Stool routine', 'Stool analysis', 'Stool detail report', 'Stool examination', 'Stool complete'], 'prep' => 'Fresh stool (within 1-2 hours) in a clean wide-mouth container; no urine or toilet-water contamination.']),
    T('STOCC', 'Stool Occult Blood (FOBT / FIT)', 'URS-STL', 'STL', 'STC', 6, [O('FOB', 'Occult Blood', ['Negative', '!Positive'], 'Negative')], ['alias' => ['Occult blood', 'FOBT', 'FIT', 'Stool for blood', 'Hidden blood in stool'], 'method' => 'Immunochemical (FIT) / guaiac', 'prep' => 'Guaiac method: avoid red meat, aspirin / NSAIDs and vitamin C for 3 days.']),
    T('STOP', 'Stool for Ova & Parasites (Concentration Technique)', 'URS-STL', 'STL', 'STC', 8, [O('OP-OVA', 'Ova / Cysts / Parasites', ['Not seen', '!Seen'], 'Not seen'), X('OP-ID', 'Organism(s) Identified')], ['alias' => ['Stool O&P', 'Ova parasites', 'Stool for ova', 'Stool for worms', 'Stool parasites', 'Stool O/P', 'Giardia stool'], 'method' => 'Direct + formol-ether concentration', 'prep' => 'Three samples on alternate days improve sensitivity.']),
    Q('STFAT', 'Stool Fat (Sudan III Stain)', 'URS-STL', 'STL', 'STC', 24, ['Negative', '!Positive'], 'Negative', ['alias' => ['Fecal fat', 'Steatorrhoea']]),
    Q('STRS', 'Stool Reducing Substances / pH', 'URS-STL', 'STL', 'STC', 6, ['Negative', '!Positive'], 'Negative', ['alias' => ['Stool sugar', 'Lactose intolerance stool']]),
    S('STELAS', 'Faecal Elastase-1', 'URS-STL', 'STL', 'STC', 120, 'ug/g', 0, ['A 0d- 200 -'], ['out' => true]),
    Q('STHPYL', 'Stool for Helicobacter pylori Antigen', 'URS-STL', 'STL', 'STC', 6, ['Negative', '!Positive'], 'Negative', ['alias' => ['HP stool antigen']]),
    Q('STLEUK', 'Stool for Faecal Leucocytes', 'URS-STL', 'STL', 'STC', 4, ['Absent', '!Present'], 'Absent'),

    // Semen
    T('SEMEN', 'Semen Analysis (WHO 6th Edition)', 'URS-SEM', 'SMN', 'SCN', 6, [
        H('SM-MAC', 'Macroscopic', [
            N('SM-VOL', 'Volume', 'mL', 1, ['M 18y- 1.4 -']), X('SM-COL', 'Colour / Appearance'), X('SM-LIQ', 'Liquefaction Time', ['M 18y- - - - -|Within 60 min']), N('SM-PH', 'pH', null, 1, ['M 18y- 7.2 -']), X('SM-VISC', 'Viscosity'),
        ]),
        H('SM-MIC', 'Microscopic', [
            N('SM-CONC', 'Sperm Concentration', 'million/mL', 1, ['M 18y- 16 -']), N('SM-TOT', 'Total Sperm Count', 'million/ejaculate', 0, ['M 18y- 39 -']),
            N('SM-MOT', 'Total Motility (PR+NP)', '%', 0, ['M 18y- 42 -']), N('SM-PRG', 'Progressive Motility (PR)', '%', 0, ['M 18y- 30 -']), N('SM-NP', 'Non-progressive Motility (NP)', '%', 0, []), N('SM-IM', 'Immotile', '%', 0, []),
            N('SM-VIT', 'Vitality (Eosin-Nigrosin)', '%', 0, ['M 18y- 54 -']), N('SM-NORM', 'Normal Morphology (Strict)', '%', 0, ['M 18y- 4 -']),
            N('SM-WBC', 'Pus Cells / WBC', 'million/mL', 1, ['M 18y- 0 1.0']), X('SM-AGG', 'Agglutination'), X('SM-RBC', 'RBCs'),
        ]),
        X('SM-INT', 'Interpretation (e.g. Normozoospermia / Oligozoospermia / Asthenozoospermia / Azoospermia)'),
    ], ['sex' => 'male', 'alias' => ['Semen analysis', 'Semen DR', 'Semen R/E', 'Sperm count', 'Semen report', 'SFA', 'Semen complete'], 'prep' => '2-7 days of abstinence; collect by masturbation into a sterile container, deliver within 30-60 minutes at body temperature.']),
    T('SEMEN-PV', 'Post-Vasectomy Semen Analysis', 'URS-SEM', 'SMN', 'SCN', 6, [O('PV-SP', 'Spermatozoa', ['Not seen', '!Seen (non-motile)', '!Seen (motile)'], 'Not seen'), X('PV-COM', 'Comments')], ['sex' => 'male', 'prep' => 'At least 12 weeks after vasectomy and 20 ejaculations.']),
    Q('SEMFRUC', 'Semen Fructose', 'URS-SEM', 'SMN', 'SCN', 24, ['Present', '!Absent'], 'Present', ['sex' => 'male']),
    Q('ASAB', 'Anti-Sperm Antibodies (MAR Test)', 'URS-SEM', 'SMN', 'SCN', 24, ['Negative (< 50%)', '!Positive (>= 50%)'], 'Negative', ['sex' => 'male', 'out' => true]),

    // Body fluids
    T('FLUID-RE', 'Body Fluid Routine Examination (Pleural / Ascitic / Synovial)', 'URS-FLD', 'FLD', 'SCN', 6, [
        X('FL-TYPE', 'Fluid Type'), X('FL-APP', 'Appearance'), N('FL-WBC', 'Total Cell Count', '/uL', 0, []), X('FL-DIFF', 'Differential Count'),
        N('FL-PRO', 'Fluid Protein', 'g/dL', 1, []), N('FL-GLU', 'Fluid Glucose', 'mg/dL', 0, []), N('FL-LDH', 'Fluid LDH', 'U/L', 0, []), X('FL-COM', 'Comments (Transudate / Exudate by Light criteria)'),
    ], ['alias' => ['Pleural fluid DR', 'Ascitic fluid DR', 'Ascitic fluid R/E', 'Fluid analysis', 'Pleural fluid analysis', 'Synovial fluid R/E'], 'prep' => 'Paired serum protein / LDH for Light criteria; EDTA aliquot for cell count.']),
    T('SAAG', 'Serum-Ascites Albumin Gradient (SAAG)', 'URS-FLD', 'FLD', 'SCN', 8, [N('SA-FA', 'Ascitic Fluid Albumin', 'g/dL', 1, []), N('SA-SA', 'Serum Albumin', 'g/dL', 1, []), F('SA-G', 'SAAG', 'g/dL', 1, '[SA-SA]-[SA-FA]', ['A 18y- - - - -|SAAG of 1.1 g/dL or more indicates portal hypertension (high gradient); below 1.1 g/dL is non-portal-hypertensive ascites'])], ['alias' => ['SAAG'], 'prep' => 'Serum albumin drawn the same day as the ascitic fluid; the gradient is unreliable in diuretic-treated patients.']),
    T('SYNOV', 'Synovial Fluid for Crystals', 'URS-FLD', 'FLD', 'SCN', 8, [O('SY-CRY', 'Crystals', ['Not seen', '!Monosodium urate (negatively birefringent)', '!Calcium pyrophosphate (positively birefringent)'], 'Not seen')], ['alias' => ['Gout crystals', 'Joint fluid crystals']]),
];
