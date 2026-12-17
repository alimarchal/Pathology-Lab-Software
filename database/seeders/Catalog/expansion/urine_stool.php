<?php

require_once __DIR__.'/_dsl.php';

$sample24 = 'Collect all urine for exactly 24 hours: discard the first morning void, collect every later void including the next morning first void. Keep cool; record total volume.';
$fluidNote = 'Body-fluid chemistry has no universal reference limits: interpret with the paired serum value and the clinical question (Light criteria for pleural fluid, SAAG for ascites). Record the fluid source. ORDER PROMPT: send a paired serum drawn the same day for protein, LDH, albumin, glucose, bilirubin and creatinine (fluid:serum ratios; urinoma needs fluid:serum creatinine).';
$src = ['Pleural', 'Ascitic (peritoneal)', 'Pericardial', 'Synovial', 'Drain / collection fluid', 'Cyst fluid', 'Other (specify)'];

/** generic body-fluid analyte: fluid source selector + one numeric result, no number invented */
$fluid = function (string $code, string $name, string $unit, int $dec, array $alias, array $gap, string $prep = '', string $cont = 'SCN') use ($src, $fluidNote): array {
    return T($code, $name.' (Body Fluid)', 'URS-FLD', 'FLD', $cont, 6, [O($code.'-SRC', 'Fluid Source', $src), N($code, $name, $unit, $dec, [])],
        ['alias' => $alias, 'gap' => $gap, 'prep' => trim($prep.' '.$fluidNote)]);
};
$fq = fn (string $code, string $name, array $alias, array $gap, string $prep = '') => T($code, $name.' (Body Fluid)', 'URS-FLD', 'FLD', 'SCN', 6, [O($code.'-SRC', 'Fluid Source', $src), O($code, $name, ['Negative', '!Positive'])],
    ['alias' => $alias, 'gap' => $gap, 'prep' => trim($prep.' Qualitative; compare with the clinical context.')]);

return [
    // ---- generic body-fluid chemistry (pleural / ascitic / pericardial / synovial / drain / cyst)
    $fluid('FL-ALB', 'Albumin', 'g/dL', 1, ['Fluid Albumin', 'Albumin (Fluid)', 'Ascitic fluid albumin', 'Pleural fluid albumin'], ['FL-ALBU'], 'Paired serum albumin needed for SAAG (see SAAG).'),
    $fluid('FL-AMY', 'Amylase', 'U/L', 0, ['Fluid Amylase', 'Fluid for Amylase', 'Pancreatic ascites amylase', 'Pleural amylase'], ['FL-AMYL'], 'Markedly raised fluid amylase suggests pancreatic ascites / pseudocyst or oesophageal rupture (pleural).'),
    $fluid('FL-BILI', 'Bilirubin Total', 'mg/dL', 1, ['Bilirubin Total (Fluid)', 'Fluid bilirubin'], ['FL-BILI']),
    $fluid('FL-CHL', 'Chloride', 'mmol/L', 0, ['Chloride (Fluid)', 'Fluid chloride'], ['FL-CHLO']),
    $fluid('FL-CHOL', 'Cholesterol', 'mg/dL', 0, ['Cholesterol (Fluid)', 'Pleural fluid cholesterol'], ['FL-CHOL'], 'Pleural fluid cholesterol is one of the alternative exudate criteria.'),
    $fluid('FL-CRE', 'Creatinine', 'mg/dL', 2, ['Fluid Creatinine', 'Fluid for Creatinine', 'Drain fluid creatinine'], ['FL-CREA'], 'Drain fluid creatinine helps to detect a urinoma / urine leak.'),
    $fluid('FL-GLU', 'Glucose', 'mg/dL', 0, ['Fluid glucose', 'Pleural fluid glucose', 'Ascitic fluid glucose', 'Fluid sugar'], ['FLUID-GLU'], 'Collect in a FLUORIDE (grey) tube if analysis is delayed.', 'FLU'),
    $fluid('FL-LDH', 'LDH', 'U/L', 0, ['Fluid LDH', 'Pleural fluid LDH', 'Ascitic fluid LDH', 'LDH (Fluid)'], ['FLUID-LDH'], 'Send a simultaneous serum LDH for the fluid/serum ratio (Light criteria).'),
    $fluid('FL-PRO', 'Total Protein', 'g/dL', 1, ['Fluid protein', 'Pleural fluid protein', 'Ascitic fluid protein', 'Fluid total protein'], ['FLUID-PRO'], 'Send a simultaneous serum protein for the fluid/serum ratio (Light criteria).'),
    $fluid('FL-LAC', 'Lactate', 'mmol/L', 1, ['Lactate Leve (Fluid)', 'Lactate Level (Fluid)', 'Fluid lactate'], ['FL-LACTLEV'], 'Fluoride (grey) tube, on ice, analyse promptly.', 'FLU'),
    $fluid('FL-LIP', 'Lipase', 'U/L', 0, ['Fluid Lipase', 'Lipase (Fluid)'], ['FL-LIPA']),
    $fluid('FL-K', 'Potassium', 'mmol/L', 1, ['Fluid for Potassium', 'Fluid potassium'], ['FL-POTA']),
    $fluid('FL-NA', 'Sodium', 'mmol/L', 0, ['Fluid for Sodium', 'Fluid sodium'], ['FL-SODI']),
    $fluid('FL-PH', 'pH', '', 2, ['Fluid pH', 'pH (Fluid)', 'Pleural fluid pH'], ['FL-PH'], 'Pleural fluid pH needs an anaerobic heparinised syringe (blood-gas analyser), not a tube: collect in a heparinised ABG syringe, expel air, cap, analyse immediately.', 'ABGS'),
    $fluid('FL-TG', 'Triglycerides', 'mg/dL', 0, ['Triglycerides (Fluid)', 'ASF Triglycerides', 'Ascitic fluid triglycerides', 'Chylous fluid triglycerides'], ['FTGL', 'FL-TRIG'], 'Pleural fluid triglycerides above 110 mg/dL support chylothorax (with chylomicrons); ascitic and pancreatic fluid have their own decision limits.'),
    $fluid('FL-UA', 'Uric Acid', 'mg/dL', 1, ['Uric Acid (Fluid)', 'Fluid uric acid'], ['FL-ACIDURI']),
    $fluid('FL-URE', 'Urea', 'mg/dL', 0, ['Fluid Urea', 'Urea (Fluid)', 'Drain Urine for Urea'], ['FL-UREA']),
    $fq('FL-BPIG', 'Bile Pigment', ['Fluid for Bile Pigment', 'Bile pigment (fluid)'], ['FL-BILEPIG']),
    $fq('FL-BSALT', 'Bile Salt', ['Bile Salt (Fluid)', 'Fluid for Bile Salt'], ['FL-BILESAL']),
    $fq('FL-RAF', 'Rheumatoid Factor', ['Fluid for RA Factor', 'RA factor (fluid)', 'Synovial fluid RF'], ['FL-FACTRA']),
    T('FL-AGR', 'Albumin / Globulin Ratio (Body Fluid)', 'URS-FLD', 'FLD', 'SCN', 6, [N('FAG-A', 'Fluid Albumin', 'g/dL', 1, []), N('FAG-P', 'Fluid Total Protein', 'g/dL', 1, []), F('FAG-G', 'Fluid Globulin', 'g/dL', 1, '[FAG-P]-[FAG-A]', []), F('FAG-R', 'Fluid A/G Ratio', null, 2, '[FAG-A]/[FAG-G]', [])],
        ['alias' => ['Fluid A/G Ratio'], 'gap' => ['FL-RATI'], 'prep' => $fluidNote]),
    T('LIGHT', "Pleural Fluid - Light's Criteria (Exudate vs Transudate)", 'URS-FLD', 'FLD', 'SCN', 6, [
        N('LT-FP', 'Pleural Fluid Protein', 'g/dL', 1, []), N('LT-SP', 'Serum Protein', 'g/dL', 1, []), N('LT-FL', 'Pleural Fluid LDH', 'U/L', 0, []), N('LT-SL', 'Serum LDH', 'U/L', 0, []), N('LT-ULN', 'Serum LDH Upper Limit of Normal (lab)', 'U/L', 0, []),
        F('LT-PR', 'Fluid / Serum Protein Ratio', null, 2, '[LT-FP]/[LT-SP]', ['A 18y- - 0.5|Above 0.5 supports an exudate']),
        F('LT-LR', 'Fluid / Serum LDH Ratio', null, 2, '[LT-FL]/[LT-SL]', ['A 18y- - 0.6|Above 0.6 supports an exudate']),
        F('LT-LU', 'Fluid LDH / Upper Limit of Normal of Serum LDH', null, 2, '[LT-FL]/[LT-ULN]', ['A 18y- - 0.67|Above two-thirds of the serum ULN supports an exudate']),
    ], ['alias' => ["Light's criteria", 'Exudate transudate criteria', 'Pleural fluid exudate criteria'], 'prep' => 'One or more criteria met = exudate. Simultaneous serum protein and LDH (same day) are required. In diuretic-treated patients a transudate may be misclassified: check the serum-pleural albumin gradient (above 1.2 g/dL suggests transudate).']),
    T('FL-NASGLU', 'Nasal / Ear Secretion Glucose (CSF Leak Screen)', 'URS-FLD', 'FLD', 'SCN', 4, [N('NSG-V', 'Glucose', 'mg/dL', 0, []), X('NSG-C', 'Comment')],
        ['alias' => ['Nasal Secretions for Glucose', 'CSF rhinorrhoea glucose'], 'gap' => ['NASSECGL'], 'prep' => 'Collect free-flowing fluid on a clean container, not on cotton; contamination with tears or mucus lowers specificity. Confirm with beta-2 transferrin (B2TRANS).']),
    T('BALEXAM', 'Bronchoalveolar Lavage (BAL) Fluid Examination - Cell Count and Differential', 'URS-FLD', 'BAL', 'SCN', 8, [
        N('BAL-VOL', 'Recovered Volume', 'mL', 0, []), N('BAL-TLC', 'Total Cell Count', '/uL', 0, []), N('BAL-NEU', 'Neutrophils', '%', 0, []), N('BAL-LYM', 'Lymphocytes', '%', 0, []), N('BAL-MAC', 'Macrophages', '%', 0, []), N('BAL-EOS', 'Eosinophils', '%', 0, []), X('BAL-C', 'Comment'),
    ], ['alias' => ['Brochial ALveolar Lavage Examination', 'BAL cell count', 'BAL differential', 'Bronchoalveolar lavage'], 'gap' => ['BAL'], 'prep' => 'Send fresh at room temperature within 1 hour; culture, AFB, fungal and cytology are ordered separately.']),
    // ---- CSF chemistry (adult/child references are textbook-level; neonatal values differ)
    S('CSF-GLU', 'Glucose (CSF)', 'URS-FLD', 'CSF', 'SCN', 4, 'mg/dL', 0, ['A 28d- 40 70'], ['alias' => ['CSF glucose', 'Glucose CSF'], 'gap' => ['CSF-GLU'], 'prep' => 'Paired plasma glucose drawn within 1 hour; CSF/plasma ratio normally above 0.6. Do not refrigerate before analysis. Marked hypoglycorrhachia is a call-back result per laboratory policy (limit is lab-defined).']),
    S('CSF-PRO', 'Total Protein (CSF)', 'URS-FLD', 'CSF', 'SCN', 4, 'mg/dL', 0, ['A 28d- 15 45'], ['alias' => ['CSF protein', 'Protein CSF'], 'gap' => ['CSF-PRO'], 'prep' => 'Neonates have higher normal values; xanthochromic or bloody CSF raises protein (about 1 mg/dL per 1000 RBC/uL).']),
    S('CSF-CHL', 'Chloride (CSF)', 'URS-FLD', 'CSF', 'SCN', 4, 'mmol/L', 0, ['A 28d- 118 132'], ['alias' => ['CSF chloride']]),
    ASY('CSF-LAC', 'Lactate (CSF)', 'URS-FLD', 'CSF', 'SCN', 4, 'mmol/L', 1, ['alias' => ['Lactate Level (CSF)', 'CSF lactate'], 'gap' => ['CSF-LACT'], 'prep' => 'Raised in bacterial, fungal and tuberculous meningitis; use the lab-established cut-off. Avoid blood contamination.']),
    ASY('CSF-LDH', 'LDH (CSF)', 'URS-FLD', 'CSF', 'SCN', 6, 'U/L', 0, ['alias' => ['CSF LDH', 'LDH CSF'], 'gap' => ['CSF-LDH']]),
    ASY('CSF-ALB', 'Albumin (CSF)', 'URS-FLD', 'CSF', 'SCN', 8, 'mg/dL', 1, ['alias' => ['Albumin CSF', 'CSF albumin'], 'gap' => ['CSF-ALBU'], 'prep' => 'Send with a paired serum albumin for the albumin quotient (CSF-ALBQ).']),
    ASY('CSF-PH', 'pH (CSF)', 'URS-FLD', 'CSF', 'SCN', 2, '', 2, ['alias' => ['CSF pH', 'pH (CSF)'], 'gap' => ['CSF-PH']]),
    ASY('CSF-SG', 'Specific Gravity (CSF)', 'URS-FLD', 'CSF', 'SCN', 2, '', 3, ['alias' => ['CSF specific gravity', 'Specific Gravity (CSF)'], 'gap' => ['CSF-GRAVSP']]),
    T('CSF-CC', 'CSF Cell Count and Differential', 'URS-FLD', 'CSF', 'SCN', 2, [
        N('CCC-TLC', 'Total Leucocyte Count', '/uL', 0, ['A 0d-28d 0 30', 'A 28d- 0 5']), N('CCC-RBC', 'Red Cell Count', '/uL', 0, []),
        N('CCC-POL', 'Polymorphs', '%', 0, []), N('CCC-LYM', 'Lymphocytes', '%', 0, []), X('CCC-C', 'Comment (turbidity / xanthochromia / clot)'),
    ], ['alias' => ['CSF cell count', 'CSF TLC DLC', 'CSF cytology count'], 'prep' => 'Count within 1 hour (cells lyse); use the tube with the lowest blood contamination. Red cells are reported without a limit (any count after a traumatic tap is expected); correct for traumatic tap only per lab SOP. CRITICAL: organisms seen on the Gram stain or a markedly raised WBC count is telephoned to the clinician at once and the call is recorded (limits are lab-defined).']),
    T('CSF-GLR', 'CSF / Plasma Glucose Ratio', 'URS-FLD', 'CSF', 'SCN', 4, [N('GLR-C', 'CSF Glucose', 'mg/dL', 0, []), N('GLR-P', 'Plasma Glucose (paired)', 'mg/dL', 0, []), F('GLR-R', 'CSF / Plasma Glucose Ratio', null, 2, '[GLR-C]/[GLR-P]', ['A 28d- 0.6 - - -|Below about 0.4 suggests bacterial, tuberculous or fungal meningitis'])],
        ['alias' => ['CSF glucose ratio']]),
    T('CSF-ALBQ', 'CSF / Serum Albumin Quotient (QAlb, x 10^-3)', 'URS-FLD', 'CSF', 'SCN', 8, [N('QA-C', 'CSF Albumin', 'mg/dL', 1, []), N('QA-S', 'Serum Albumin', 'g/dL', 2, []), F('QA-R', 'Albumin Quotient (x 10^-3)', null, 1, '[QA-C]/[QA-S]', ['A 28d- - - - -|Upper limit is age-dependent (about 4 + age/15, x 10^-3); interpret against the lab-defined limit'])],
        ['alias' => ['Albumin quotient', 'Blood-CSF barrier function']]),
    // ---- urine (spot)
    Q('SHEM', 'Urine Hemosiderin (Prussian Blue)', 'URS-URN', 'URN', 'URC', 24, ['Not seen', '!Seen'], 'Not seen', ['alias' => ['Hemosiderin', 'Hemosiderin (Urine)', 'Urine haemosiderin'], 'gap' => ['SHEM'], 'method' => 'Prussian blue stain of urinary sediment', 'prep' => 'First morning concentrated specimen; positive after intravascular haemolysis (days later).']),
    T('UACANTH', 'Urine Acanthocytes / Dysmorphic RBC (Spot)', 'URS-URN', 'URN', 'URC', 6, [N('UAC-P', 'Acanthocytes', '%', 0, []), X('UAC-C', 'Comment')], ['alias' => ['Acanthocytes (Spot Urine)', 'Dysmorphic red cells'], 'gap' => ['ACANTHOC'], 'method' => 'Phase-contrast microscopy', 'prep' => 'Fresh first morning urine; 5% or more acanthocytes suggests glomerular bleeding (lab-defined threshold).']),
    T('UANGAP', 'Urine Anion Gap (Spot)', 'URS-URN', 'URN', 'URC', 6, [N('UAG-NA', 'Urine Sodium', 'mmol/L', 0, []), N('UAG-K', 'Urine Potassium', 'mmol/L', 0, []), N('UAG-CL', 'Urine Chloride', 'mmol/L', 0, []), F('UAG-R', 'Urine Anion Gap', 'mmol/L', 0, '[UAG-NA]+[UAG-K]-[UAG-CL]', [])],
        ['alias' => ['Anion Gap (Urine)', 'Urinary anion gap'], 'gap' => ['UANION'], 'prep' => 'A negative gap suggests adequate urinary ammonium excretion (GI bicarbonate loss); a positive gap in metabolic acidosis suggests a renal tubular defect.']),
    T('UCLCRE', 'Urine Chloride / Creatinine Ratio (Spot)', 'URS-URN', 'URN', 'URC', 6, [N('UCC-CL', 'Urine Chloride', 'mmol/L', 0, []), N('UCC-CR', 'Urine Creatinine', 'mg/dL', 1, []), F('UCC-R', 'Chloride / Creatinine Ratio', null, 2, '[UCC-CL]/[UCC-CR]', [])],
        ['alias' => ['Chloride/Creatinine Ratio (Spot Urine)'], 'gap' => ['CHLCRERA']]),
    Q('UHEMOGL', 'Urine Free Haemoglobin (Spot)', 'URS-URN', 'URN', 'URC', 6, ['Not detected', '!Detected'], 'Not detected', ['alias' => ['Hemoglobin (Spot Urine)', 'Urine Hemoglobin', 'Urine Hb'], 'gap' => ['HEMOGLOB', 'UHB'], 'prep' => 'Fresh urine; dipstick-blood positivity with no red cells on microscopy suggests haemoglobinuria or myoglobinuria (see URMYO).']),
    ASY('UPHOS', 'Urine Phosphate (Spot)', 'URS-URN', 'URN', 'URC', 6, 'mg/dL', 1, ['alias' => ['Phosphate (Spot Urine)', 'Urine Phosphorus (Spot)'], 'gap' => ['PHOSPHAT', 'UPH']]),
    ASY('UMG', 'Urine Magnesium (Spot)', 'URS-URN', 'URN', 'URC', 6, 'mg/dL', 1, ['alias' => ['Urine Magnesium'], 'gap' => ['UMG']]),
    T('UUACR', 'Urine Uric Acid / Creatinine Ratio (Spot)', 'URS-URN', 'URN', 'URC', 6, [N('UUA-U', 'Urine Uric Acid', 'mg/dL', 1, []), N('UUA-C', 'Urine Creatinine', 'mg/dL', 1, []), F('UUA-R', 'Uric Acid / Creatinine Ratio', null, 2, '[UUA-U]/[UUA-C]', [])],
        ['alias' => ['Uric Acid/Creatinine Ratio (Spot Urine)', 'Urine urate/Crea Ratio (Spot)'], 'gap' => ['UACR', 'UUCR'], 'prep' => 'Reference limits are strongly age-dependent in children; use the lab-defined age table.']),
    ASY('UALCOHOL', 'Urine Alcohol (Ethanol) Concentration', 'URS-URN', 'URN', 'URC', 6, 'mg/dL', 0, ['alias' => ['Urine Alcohol Concentration', 'Urine ethanol'], 'gap' => ['ALCCON'], 'method' => 'Enzymatic / headspace GC', 'prep' => 'Sealed container with no air space; medico-legal chain of custody if required.']),
    Q('USCHISTO', 'Urine for Schistosoma haematobium Eggs', 'URS-URN', 'URN', 'URC', 24, ['Not seen', '!Eggs seen'], 'Not seen', ['alias' => ['Urine for Schistosomiasis', 'Bilharzia urine'], 'gap' => ['SCHU'], 'prep' => 'Terminal urine collected between 10:00 and 14:00 (peak egg excretion); concentrate by sedimentation or filtration.']),
    Q('ULEGION', 'Legionella pneumophila Urinary Antigen', 'URS-URN', 'URN', 'URC', 6, ['Negative', '!Positive'], 'Negative', ['alias' => ['Urine Legionella', 'Legionella antigen'], 'gap' => ['LEGIONEL'], 'method' => 'Immunochromatography', 'prep' => 'Detects serogroup 1 only; may stay positive for weeks.']),
    Q('UPBGSPOT', 'Urine Porphobilinogen (Spot, Screening)', 'URS-URN', 'URN', 'URC', 6, ['Negative', '!Positive'], 'Negative', ['alias' => ['Urine Porphobilinogen (Spot)', 'Urine PBG qualitative', 'Watson-Schwartz test'], 'gap' => ['PORPHOBI'], 'prep' => 'Fresh random urine during an acute attack, protected from light; a positive screen needs quantitative PBG (U24PBG).']),
    ASY('UPROSPOT', 'Urine Protein (Spot, Quantitative)', 'URS-URN', 'URN', 'URC', 4, 'mg/dL', 0, ['alias' => ['Protein (Spot Urine)', 'Spot urine protein quantitative'], 'method' => 'Pyrogallol red / turbidimetric', 'prep' => 'For a protein-to-creatinine ratio order PCR-SPOT; this test reports concentration only and NO 24-hour limits apply to a spot value.']),
    T('UMETSPOT', 'Urine Metanephrine (Spot)', 'URS-URN', 'URN', 'URC', 120, [N('UMS-M', 'Metanephrine (spot concentration)', 'ug/L', 0, []), N('UMS-C', 'Urine Creatinine', 'mg/dL', 1, []), F('UMS-R', 'Metanephrine / Creatinine', 'ug/g creat', 0, '[UMS-M]/([UMS-C]/100)', AR())],
        ['alias' => ['Urine Metanephrine'], 'out' => true, 'method' => 'LC-MS/MS', 'prep' => 'Spot urine with creatinine for correction; the ratio is reported per gram of creatinine and NO 24-hour limits apply. A 24-hour collection (U24VMA) is preferred for screening.']),
    T('UNMETSPOT', 'Urine Normetanephrine (Spot)', 'URS-URN', 'URN', 'URC', 120, [N('UNM-M', 'Normetanephrine (spot concentration)', 'ug/L', 0, []), N('UNM-C', 'Urine Creatinine', 'mg/dL', 1, []), F('UNM-R', 'Normetanephrine / Creatinine', 'ug/g creat', 0, '[UNM-M]/([UNM-C]/100)', AR())],
        ['alias' => ['Urine Nor-metanephrine', 'Urine Normetanephrine'], 'out' => true, 'method' => 'LC-MS/MS', 'prep' => 'Spot urine with creatinine for correction; NO 24-hour limits apply to a spot value.']),
    ASY('UALBSPOT', 'Urine Albumin (Spot, Concentration)', 'URS-URN', 'URN', 'URC', 6, 'mg/L', 1, ['alias' => ['Urine Albumin (Spot)', 'Spot urine albumin'], 'prep' => 'Concentration only (mg/L); the albumin / creatinine ratio in mg/g is MALB. A spot concentration is not interchangeable with the ratio.']),
    T('URSTIME', 'Urine Sugar - Timed Series (30 min to 3 hours)', 'URS-URN', 'URN', 'URC', 4, [
        O('UST-30', 'Urine Sugar 30 min', $neg = ['Negative', '!Trace', '!1+', '!2+', '!3+', '!4+'], 'Negative'), O('UST-60', 'Urine Sugar 1 hr', $neg, 'Negative'), O('UST-90', 'Urine Sugar 1.5 hr', $neg, 'Negative'),
        O('UST-120', 'Urine Sugar 2 hr', $neg, 'Negative'), O('UST-150', 'Urine Sugar 2.5 hr', $neg, 'Negative'), O('UST-180', 'Urine Sugar 3 hr', $neg, 'Negative'),
    ], ['alias' => ['Timed urine sugar'], 'method' => 'Benedict / dipstick glucose', 'prep' => 'Void and discard, give the glucose load, then collect each timed void in a separate labelled container.']),
    // ---- 24-hour urine
    ASY('U24CU', 'Copper (24-hour Urine)', 'URS-24H', 'URN24', 'U24', 168, 'ug/24h', 0, ['alias' => ['24 Hour Urine Copper', '24 Hrs. Urine for Copper', '24 Hour Urine Copper Outsource', 'Urine copper 24 h'], 'out' => true, 'gap' => ['24UCO'], 'prep' => $sample24.' Use an acid-washed, metal-free bottle (Wilson disease work-up).']),
    ASY('U24AMY', 'Amylase (24-hour Urine)', 'URS-24H', 'URN24', 'U24', 24, 'U/24h', 0, ['alias' => ['Amylase (24 Hours Urine)', 'Urine amylase 24 h'], 'gap' => ['AMY24HOU'], 'prep' => $sample24]),
    ASY('U24PBG', 'Porphobilinogen (24-hour Urine, Quantitative)', 'URS-24H', 'URN24', 'U24', 168, 'mg/24h', 1, ['alias' => ['Porphobilinogen (24 Hrs Urine)', 'Urine PBG 24 h'], 'out' => true, 'gap' => ['POR24HRS'], 'prep' => $sample24.' Protect from light; no preservative unless the lab states one. In a suspected acute porphyria attack the safe route is a SPOT PBG with creatinine the same day (UPBGSPOT); do not wait for this send-out.']),
    T('U24ACR', 'Urine Albumin / Creatinine Ratio (24-hour Collection)', 'URS-24H', 'URN24', 'U24', 24, [N('U24A-A', 'Albumin (24 h)', 'mg/24h', 1, []), N('U24A-C', 'Creatinine (24 h)', 'mg/24h', 0, []), F('U24A-R', 'Albumin / Creatinine Ratio', 'mg/g', 0, '[U24A-A]/([U24A-C]/1000)', ['A 18y- - 30|Below 30 mg/g normal to mildly increased (KDIGO A1); 30-300 moderately increased; above 300 severely increased'])],
        ['alias' => ['24 Hrs. Urine Micro Albumin Creatinine ratio', '24 hour urine albumin creatinine ratio'], 'prep' => $sample24]),
    // ---- semen
    T('SPERMRET', 'Sperm Retrieval Specimen (TESA / PESA / MESA) - Sperm Screening', 'URS-SEM', 'SMN', 'SCN', 6, [O('SRET-R', 'Spermatozoa', ['Seen', '!Not seen']), X('SRET-M', 'Motility / Morphology'), X('SRET-C', 'Comment')],
        ['sex' => 'male', 'alias' => ['(TESA/PESA/MESA) for sperms screening', 'TESA', 'PESA', 'MESA', 'Testicular sperm screening'], 'gap' => ['TPMSS'], 'prep' => 'Specimen collected at the time of the procedure in sterile medium; deliver immediately to the lab at body temperature.']),
    S('SLPC', 'Semen Leukocytes (Peroxidase-positive Cells)', 'URS-SEM', 'SMN', 'SCN', 24, '10^6/mL', 1, ['M 12y- - 1'], ['sex' => 'male', 'alias' => ['Semen for Leukocytes/Pus Cells', 'Semen pus cells', 'Semen leucocytes'], 'gap' => ['SLPC'], 'method' => 'Peroxidase stain / microscopy']),
    // ---- stool
    ASY('QFIT', 'Faecal Immunochemical Test - Quantitative (QFIT)', 'URS-STL', 'STL', 'STC', 72, 'ug Hb/g faeces', 0, ['alias' => ['Quantitative Faecal Immunochemical Test', 'Quantitative FIT', 'Quantitative faecal occult blood'], 'out' => true, 'method' => 'Immunoturbidimetry', 'prep' => 'Collect with the manufacturer sampling device; no dietary restriction; avoid collection during menstruation or haemorrhoidal bleeding.']),
];
