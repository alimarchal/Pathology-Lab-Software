<?php

require_once __DIR__.'/helpers.php';

$ALT = ['M 18y- 0 41 - 1000', 'F 18y- 0 33 - 1000', 'A 0d-18y 0 40 - 1000'];
$AST = ['M 18y- 0 40 - 1000', 'F 18y- 0 32 - 1000', 'A 0d-28d 0 100', 'A 28d-18y 0 50'];
$ALP = ['A 0d-28d 90 273', 'A 28d-1y 134 518', 'A 1y-10y 156 369', 'A 10y-18y 141 460', 'A 18y- 40 129'];
$BILT = ['A 0d-28d 0.2 12.0 - 15.0', 'A 28d- 0.2 1.2 - 15.0'];  // neonatal: call > 15 mg/dL; use NBIL (age-in-hours nomogram) for term/near-term jaundice work-up
$BILD = ['A 0d-28d 0.0 1.0', 'A 28d- 0.0 0.3'];  // neonate: > 1.0 mg/dL or > 20% of total = cholestasis, urgent
$BILI = ['A 0d-28d 0.1 11.0', 'A 28d- 0.1 0.9'];
$GGT = ['M 18y- 8 61', 'F 18y- 5 36', 'A 0d-18y 5 40'];
$TP = ['A 0d-28d 4.6 7.0', 'A 28d-1y 5.1 7.3', 'A 1y-18y 6.0 8.0', 'A 18y- 6.4 8.3'];
$ALB = ['A 0d-28d 2.8 4.4', 'A 28d-18y 3.8 5.4', 'A 18y- 3.5 5.2 1.5 -'];
$UREA = ['A 0d-1y 5 35', 'A 1y-18y 10 38', 'A 18y- 15 45 - 200'];
$CREAT = ['A 0d-28d 0.3 1.0', 'A 28d-1y 0.2 0.4', 'A 1y-12y 0.3 0.7', 'A 12y-18y 0.5 1.0', 'M 18y- 0.7 1.3 - 5.0', 'F 18y- 0.6 1.1 - 5.0'];  // call limit 5 mg/dL; dialysis units may prefer 7-10
$URIC = ['A 0d-18y 2.0 5.5', 'M 18y- 3.4 7.0 - 12', 'F 18y- 2.4 5.7 - 12'];
$NA = ['A 0d- 136 145 120 160'];
$K = ['A 0d-28d 3.7 5.9 2.5 7.5', 'A 28d-1y 3.7 5.9 2.5 7.5', 'A 1y-18y 3.4 4.7 2.5 6.5', 'A 18y- 3.5 5.1 2.5 6.5'];
$CL = ['A 0d- 98 107 80 120'];
$HCO3 = ['A 0d- 22 29 10 40'];
$CA = ['A 0d-28d 7.6 10.4 6.0 14', 'A 28d-18y 8.8 10.8 6.5 13', 'A 18y- 8.6 10.2 6.5 13'];
$PHOS = ['A 0d-1y 4.8 8.4', 'A 1y-12y 3.8 6.5', 'A 12y-18y 2.7 5.5', 'A 18y- 2.5 4.5 1.0 -'];
$MG = ['A 0d- 1.6 2.6 1.0 4.7'];
$TC = ['A 0d-18y 0 170', 'A 18y- 0 200'];  // paediatric desirable < 170
$TG = ['A 0d-10y 0 75 - 1000', 'A 10y-18y 0 90 - 1000', 'A 18y- 0 150 - 1000'];
$HDL = ['M 0d- 40 -', 'F 0d- 50 -'];
$LDL = ['A 0d-18y 0 110', 'A 18y- 0 100'];
$NHDL = ['A 0d-18y 0 120', 'A 18y- 0 130'];
$FBS = ['A 0d-28d 45 100 40 250', 'A 28d- 70 100 40 500'];  // neonatal action level 40 mg/dL
$RBS = ['A 0d-28d 45 100 40 250', 'A 28d- 70 140 40 500'];
$PPBS = ['A 0d-28d 45 140 40 250', 'A 28d- 70 140 40 500'];
$HBA1C = ['A 0d- 4.0 5.6 - 14'];
$FE = ['M 18y- 65 175', 'F 18y- 50 170', 'A 0d-18y 50 175'];
$TIBC = ['A 0d- 250 450'];
$FERR = ['M 18y- 30 400', 'F 18y- 13 150', 'A 0d-28d 25 200', 'A 28d-6m 50 200', 'A 6m-18y 7 140'];
$B12 = ['A 0d- 200 900 -'];
$FOL = ['A 0d- 3.0 17.0'];
$VITD = ['A 0d- 30 100 - 150'];
$AMY = ['A 0d- 28 100'];
$LIP = ['A 0d- 13 60'];
$CK = ['M 18y- 39 308', 'F 18y- 26 192', 'A 0d-18y 24 400'];
$CKMB = ['A 0d- 0 25'];
$LDH = ['A 0d-28d 160 450', 'A 28d-18y 120 300', 'A 18y- 140 280'];
$TNI = ['M 18y- 0 34.2 - 34.2', 'F 18y- 0 15.6 - 15.6'];  // call-now policy: any value above the 99th percentile URL (Abbott Architect hs-cTnI)

return [
    // ---- Liver ----
    T('LFT', 'Liver Function Tests (LFT)', 'CHEM-LFT', 'SER', 'SST', 6, [
        N('TBIL', 'Bilirubin Total', 'mg/dL', 2, $BILT), N('DBIL', 'Bilirubin Direct', 'mg/dL', 2, $BILD),
        F('IBIL', 'Bilirubin Indirect', 'mg/dL', 2, '[TBIL]-[DBIL]', $BILI),
        N('ALT', 'ALT (SGPT)', 'U/L', 0, $ALT), N('AST', 'AST (SGOT)', 'U/L', 0, $AST), N('ALP', 'Alkaline Phosphatase (ALP)', 'U/L', 0, $ALP),
        N('GGT', 'GGT', 'U/L', 0, $GGT), N('TP', 'Total Protein', 'g/dL', 1, $TP), N('ALB', 'Albumin', 'g/dL', 1, $ALB),
        F('GLOB', 'Globulin', 'g/dL', 1, '[TP]-[ALB]', ['A 18y- 2.0 3.5']), F('AGR', 'A/G Ratio', null, 2, '[ALB]/([TP]-[ALB])', ['A 18y- 1.1 2.2']),
    ], ['alias' => ['LFTs', 'Liver profile', 'Liver function test', 'SGPT SGOT', 'Hepatic panel', 'Jaundice profile'], 'method' => 'Photometry (IFCC / colorimetric)']),
    T('LFT-BASIC', 'LFT (Basic): Bilirubin, ALT, ALP', 'CHEM-LFT', 'SER', 'SST', 6, [
        N('TBIL', 'Bilirubin Total', 'mg/dL', 2, $BILT), N('ALT', 'ALT (SGPT)', 'U/L', 0, $ALT), N('ALP', 'Alkaline Phosphatase (ALP)', 'U/L', 0, $ALP),
    ], ['alias' => ['Basic LFT', 'Liver profile basic']]),
    S('ALT', 'ALT (SGPT)', 'CHEM-LFT', 'SER', 'SST', 4, 'U/L', 0, $ALT, ['alias' => ['SGPT', 'Alanine aminotransferase']]),
    S('AST', 'AST (SGOT)', 'CHEM-LFT', 'SER', 'SST', 4, 'U/L', 0, $AST, ['alias' => ['SGOT', 'Aspartate aminotransferase']]),
    S('ALP', 'Alkaline Phosphatase (ALP)', 'CHEM-LFT', 'SER', 'SST', 4, 'U/L', 0, $ALP, ['alias' => ['Alk phos', 'ALKP']]),
    S('GGT', 'Gamma GT (GGT)', 'CHEM-LFT', 'SER', 'SST', 4, 'U/L', 0, $GGT, ['alias' => ['Gamma glutamyl transferase', 'GGTP']]),
    T('BIL', 'Bilirubin Total & Direct', 'CHEM-LFT', 'SER', 'SST', 4, [
        N('TBIL', 'Bilirubin Total', 'mg/dL', 2, $BILT), N('DBIL', 'Bilirubin Direct', 'mg/dL', 2, $BILD), F('IBIL', 'Bilirubin Indirect', 'mg/dL', 2, '[TBIL]-[DBIL]', $BILI),
    ], ['alias' => ['Bilirubin', 'Serum bilirubin', 'Jaundice test']]),
    S('TBIL', 'Bilirubin Total', 'CHEM-LFT', 'SER', 'SST', 4, 'mg/dL', 2, $BILT, ['alias' => ['T. Bilirubin']]),
    S('ALB', 'Albumin', 'CHEM-LFT', 'SER', 'SST', 4, 'g/dL', 1, $ALB, ['alias' => ['Serum albumin']]),
    S('TP', 'Total Protein', 'CHEM-LFT', 'SER', 'SST', 4, 'g/dL', 1, $TP, ['alias' => ['Serum total protein']]),
    S('AMMONIA', 'Ammonia', 'CHEM-LFT', 'PLS', 'EDTA', 2, 'umol/L', 0, ['A 28d- 15 45 - 100'], ['alias' => ['NH3', 'Blood ammonia'], 'prep' => 'Transport on ice; analyse within 30 minutes.']),

    // ---- Renal ----
    T('RFT', 'Renal Function Tests (RFT / KFT)', 'CHEM-RFT', 'SER', 'SST', 6, [
        N('UREA', 'Blood Urea', 'mg/dL', 0, $UREA), F('BUN', 'Blood Urea Nitrogen (BUN)', 'mg/dL', 1, '[UREA]/2.14', ['A 18y- 7 21']),
        N('CREAT', 'Serum Creatinine', 'mg/dL', 2, $CREAT), N('URIC', 'Uric Acid', 'mg/dL', 1, $URIC),
        N('NA', 'Sodium (Na)', 'mmol/L', 0, $NA), N('K', 'Potassium (K)', 'mmol/L', 1, $K), N('CL', 'Chloride (Cl)', 'mmol/L', 0, $CL),
    ], ['alias' => ['KFT', 'Kidney function test', 'RFT', 'Renal profile', 'Urea creatinine electrolytes', 'U&E']]),
    T('UREA-CREAT', 'Urea & Creatinine', 'CHEM-RFT', 'SER', 'SST', 4, [
        N('UREA', 'Blood Urea', 'mg/dL', 0, $UREA), N('CREAT', 'Serum Creatinine', 'mg/dL', 2, $CREAT), F('BUN', 'BUN', 'mg/dL', 1, '[UREA]/2.14', ['A 18y- 7 21']),
    ], ['alias' => ['Urea creat', 'Renal basic']]),
    S('UREA', 'Blood Urea', 'CHEM-RFT', 'SER', 'SST', 4, 'mg/dL', 0, $UREA, ['alias' => ['Urea', 'Serum urea']]),
    T('BUN', 'Blood Urea Nitrogen (BUN)', 'CHEM-RFT', 'SER', 'SST', 4, [
        N('UREA', 'Blood Urea', 'mg/dL', 0, $UREA), F('BUN', 'Blood Urea Nitrogen (BUN)', 'mg/dL', 1, '[UREA]/2.14', ['A 18y- 7 21']),
    ], ['alias' => ['Urea nitrogen', 'BUN level'], 'prep' => 'BUN = urea / 2.14 (urea measured, BUN calculated).']),
    S('CREAT', 'Serum Creatinine', 'CHEM-RFT', 'SER', 'SST', 4, 'mg/dL', 2, $CREAT, ['alias' => ['Creatinine', 'S. Creat']]),
    S('URIC', 'Uric Acid', 'CHEM-RFT', 'SER', 'SST', 4, 'mg/dL', 1, $URIC, ['alias' => ['Serum uric acid', 'Gout test']]),
    S('EGFR', 'eGFR (CKD-EPI 2021)', 'CHEM-RFT', 'SER', 'SST', 6, 'mL/min/1.73m2', 0, ['A 18y- 90 -'], ['alias' => ['GFR', 'Estimated GFR'], 'prep' => 'Entered manually (CKD-EPI 2021 race-free equation needs age and sex). CKD G5 is eGFR < 15 mL/min/1.73m2 - a staging category, not a critical value.']),
    T('EGFRP', 'eGFR - Paediatric (Bedside Schwartz)', 'CHEM-RFT', 'SER', 'SST', 6, [
        N('EGFRP-HT', 'Height', 'cm', 0, []), N('EGFRP-SCR', 'Serum Creatinine', 'mg/dL', 2, $CREAT), F('EGFRP-GFR', 'eGFR (Bedside Schwartz)', 'mL/min/1.73m2', 0, '0.413*[EGFRP-HT]/[EGFRP-SCR]', ['A 1y-18y 90 -']),
    ], ['alias' => ['Schwartz eGFR', 'Paediatric GFR', 'Child GFR'], 'prep' => 'Children 1-17 years: eGFR = 0.413 x height (cm) / serum creatinine (mg/dL).']),
    S('CYSC', 'Cystatin C', 'CHEM-RFT', 'SER', 'SST', 48, 'mg/L', 2, ['A 18y- 0.53 0.95'], ['out' => true]),
    S('B2M', 'Beta-2 Microglobulin', 'CHEM-RFT', 'SER', 'SST', 48, 'mg/L', 2, ['A 18y- 0.8 2.2'], ['out' => true]),

    // ---- Electrolytes & minerals ----
    T('ELEC', 'Serum Electrolytes (Na, K, Cl, HCO3)', 'CHEM-ELEC', 'SER', 'SST', 4, [
        N('NA', 'Sodium (Na)', 'mmol/L', 0, $NA), N('K', 'Potassium (K)', 'mmol/L', 1, $K), N('CL', 'Chloride (Cl)', 'mmol/L', 0, $CL), N('HCO3', 'Bicarbonate (HCO3)', 'mmol/L', 0, $HCO3),
        F('AG', 'Anion Gap', 'mmol/L', 0, '[NA]-[CL]-[HCO3]', ['A 18y- 8 16']),
    ], ['alias' => ['Electrolytes', 'Na K Cl', 'S. Electrolytes', 'Lytes'], 'method' => 'Indirect ISE', 'prep' => 'Avoid haemolysed samples (falsely high K).']),
    S('NA', 'Sodium (Na)', 'CHEM-ELEC', 'SER', 'SST', 4, 'mmol/L', 0, $NA, ['alias' => ['Serum sodium']]),
    S('K', 'Potassium (K)', 'CHEM-ELEC', 'SER', 'SST', 4, 'mmol/L', 1, $K, ['alias' => ['Serum potassium']]),
    S('CL', 'Chloride (Cl)', 'CHEM-ELEC', 'SER', 'SST', 4, 'mmol/L', 0, $CL),
    S('CA', 'Calcium (Total)', 'CHEM-ELEC', 'SER', 'SST', 4, 'mg/dL', 1, $CA, ['alias' => ['Serum calcium']]),
    S('CAI', 'Calcium (Ionized)', 'CHEM-ELEC', 'WB', 'HEP', 2, 'mmol/L', 2, ['A 0d- 1.12 1.32 0.8 1.6'], ['alias' => ['Ionised calcium', 'iCa']]),
    S('PHOS', 'Phosphorus (Inorganic Phosphate)', 'CHEM-ELEC', 'SER', 'SST', 4, 'mg/dL', 1, $PHOS, ['alias' => ['Phosphate', 'Serum phosphorus']]),
    S('MG', 'Magnesium', 'CHEM-ELEC', 'SER', 'SST', 4, 'mg/dL', 1, $MG, ['alias' => ['Serum magnesium']]),
    T('CAPHOS', 'Calcium & Phosphorus (Bone Profile)', 'CHEM-ELEC', 'SER', 'SST', 6, [
        N('CA', 'Calcium (Total)', 'mg/dL', 1, $CA), N('PHOS', 'Phosphorus', 'mg/dL', 1, $PHOS), N('ALP', 'Alkaline Phosphatase', 'U/L', 0, $ALP), N('ALB', 'Albumin', 'g/dL', 1, $ALB),
        F('CACORR', 'Albumin-corrected Calcium', 'mg/dL', 1, '[CA]+0.8*(4.0-[ALB])', ['A 18y- 8.6 10.2 6.5 13']),
    ], ['alias' => ['Bone profile', 'Ca PO4', 'Calcium phosphate']]),
    S('ZN', 'Zinc (Serum)', 'CHEM-ELEC', 'SER', 'PLN', 72, 'ug/dL', 0, ['A 0d- 70 120'], ['out' => true, 'prep' => 'Use trace-element free (plain, no gel) tube.']),
    S('CU', 'Copper (Serum)', 'CHEM-ELEC', 'SER', 'PLN', 72, 'ug/dL', 0, ['M 18y- 70 140', 'F 18y- 80 155'], ['out' => true, 'prep' => 'Use trace-element free (plain, no gel) tube.']),
    S('CERU', 'Ceruloplasmin', 'CHEM-ELEC', 'SER', 'SST', 72, 'mg/dL', 0, ['A 18y- 20 60'], ['out' => true]),
    S('LITH', 'Lithium (Serum)', 'CHEM-MISC', 'SER', 'PLN', 24, 'mmol/L', 2, ['A 18y- 0.6 1.2 - 1.5'], ['alias' => ['Lithium level'], 'prep' => '12 hours post-dose trough sample; plain tube (no lithium heparin).']),

    // ---- Lipids ----
    T('LIPID', 'Lipid Profile', 'CHEM-LIP', 'SER', 'SST', 6, [
        N('TC', 'Total Cholesterol', 'mg/dL', 0, $TC), N('TG', 'Triglycerides', 'mg/dL', 0, $TG), N('HDL', 'HDL Cholesterol', 'mg/dL', 0, $HDL),
        N('LDL', 'LDL Cholesterol', 'mg/dL', 0, $LDL), F('VLDL', 'VLDL Cholesterol', 'mg/dL', 0, '[TG]/5', ['A 0d- 5 40']),
        F('NHDL', 'Non-HDL Cholesterol', 'mg/dL', 0, '[TC]-[HDL]', $NHDL), F('CHR', 'Cholesterol / HDL Ratio', null, 1, '[TC]/[HDL]', ['A 0d- 0 5.0']),
        F('LDLHDL', 'LDL / HDL Ratio', null, 1, '[LDL]/[HDL]', ['A 0d- 0 3.5']),
    ], ['fast' => true, 'prep' => '10-12 hours fasting (water allowed). Avoid alcohol for 24 hours.', 'alias' => ['Lipids', 'Cholesterol profile', 'Lipid panel', 'Fasting lipid', 'TC TG HDL LDL'], 'method' => 'Enzymatic colorimetric (direct LDL / HDL)']),
    S('CHOL', 'Cholesterol (Total)', 'CHEM-LIP', 'SER', 'SST', 4, 'mg/dL', 0, $TC, ['alias' => ['Total cholesterol', 'S. cholesterol'], 'fast' => true, 'prep' => '10-12 hours fasting preferred.']),
    S('TG', 'Triglycerides', 'CHEM-LIP', 'SER', 'SST', 4, 'mg/dL', 0, $TG, ['alias' => ['TG', 'Triglyceride'], 'fast' => true, 'prep' => '10-12 hours fasting required.']),
    S('HDL', 'HDL Cholesterol', 'CHEM-LIP', 'SER', 'SST', 4, 'mg/dL', 0, $HDL, ['alias' => ['HDL', 'Good cholesterol']]),
    S('LDL', 'LDL Cholesterol (Direct)', 'CHEM-LIP', 'SER', 'SST', 4, 'mg/dL', 0, $LDL, ['alias' => ['LDL', 'Bad cholesterol'], 'fast' => true, 'prep' => 'Overnight fast of 9-12 hours (water allowed) is preferred; a non-fasting sample is acceptable for screening if the doctor agrees. Continue usual medicines unless told otherwise.']),
    S('LPA', 'Lipoprotein (a)', 'CHEM-LIP', 'SER', 'SST', 48, 'mg/dL', 0, ['A 18y- 0 30'], ['alias' => ['Lp(a)'], 'out' => true]),
    T('APOAB', 'Apolipoprotein A1 & B', 'CHEM-LIP', 'SER', 'SST', 48, [
        N('APOA1', 'Apolipoprotein A1', 'mg/dL', 0, ['M 18y- 104 202', 'F 18y- 108 225']), N('APOB', 'Apolipoprotein B', 'mg/dL', 0, ['M 18y- 66 133', 'F 18y- 60 117']),
        F('APOBA', 'ApoB / ApoA1 Ratio', null, 2, '[APOB]/[APOA1]', ['M 18y- 0 0.9', 'F 18y- 0 0.8']),
    ], ['alias' => ['Apo A1', 'Apo B'], 'out' => true]),

    // ---- Diabetes & glucose ----
    S('FBS', 'Glucose Fasting (FBS)', 'CHEM-GLU', 'PLS', 'FLU', 4, 'mg/dL', 0, $FBS, ['fast' => true, 'prep' => '8-12 hours fasting; water allowed. Fluoride tube prevents glycolysis.', 'alias' => ['FBS', 'FBG', 'Fasting blood sugar', 'Fasting sugar', 'Sugar fasting'], 'method' => 'Hexokinase / GOD-POD']),
    S('RBS', 'Glucose Random (RBS)', 'CHEM-GLU', 'PLS', 'FLU', 2, 'mg/dL', 0, $RBS, ['alias' => ['RBS', 'Random blood sugar', 'Random sugar', 'Blood sugar', 'Sugar random', 'BSR'], 'method' => 'Hexokinase / GOD-POD']),
    S('PPBS', 'Glucose 2-hour Post Prandial (PPBS)', 'CHEM-GLU', 'PLS', 'FLU', 4, 'mg/dL', 0, $PPBS, ['alias' => ['PPBS', '2hr PP', 'Post prandial sugar', 'Post meal sugar', 'BSPP'], 'prep' => 'Sample exactly 2 hours after start of a regular meal.']),
    T('BSFR', 'Blood Sugar Fasting & 2-hr Post Prandial (FBS + PPBS)', 'CHEM-GLU', 'PLS', 'FLU', 4, [
        N('FBS', 'Glucose Fasting', 'mg/dL', 0, $FBS), N('PPBS', 'Glucose 2-hr Post Prandial', 'mg/dL', 0, $PPBS),
    ], ['alias' => ['BSF BSPP', 'Sugar fasting and post prandial'], 'fast' => true, 'prep' => 'First sample after an 8-12 hour overnight fast (water only); second sample 2 hours after the start of a normal meal. No exercise, smoking or extra snacks between the two samples; take medicines as advised by the doctor.']),
    T('HBA1C', 'HbA1c (Glycated Haemoglobin)', 'CHEM-GLU', 'WB', 'EDTA', 6, [
        N('HBA1C', 'HbA1c (NGSP)', '%', 1, $HBA1C), F('HBA1CI', 'HbA1c (IFCC)', 'mmol/mol', 0, '([HBA1C]-2.15)*10.929', ['A 0d- 20 38']), F('EAG', 'Estimated Average Glucose (eAG)', 'mg/dL', 0, '28.7*[HBA1C]-46.7'),
    ], ['alias' => ['HbA1c', 'A1c', 'Glycosylated haemoglobin', 'Glycated hemoglobin', 'Sugar average'], 'method' => 'HPLC / Immunoturbidimetry (NGSP aligned)', 'prep' => 'Unreliable in haemoglobinopathies (HbS/E/C/thalassaemia), iron-deficiency anaemia, haemolysis and within 3 months of transfusion - use fructosamine or glucose monitoring instead.']),
    T('OGTT', 'Oral Glucose Tolerance Test (OGTT, 75 g)', 'CHEM-GLU', 'PLS', 'FLU', 4, [
        N('OG0', 'Glucose Fasting', 'mg/dL', 0, ['A 0d- 70 100 40 500']), N('OG1', 'Glucose 1 hour', 'mg/dL', 0, ['A 0d- 0 180']), N('OG2', 'Glucose 2 hour', 'mg/dL', 0, ['A 0d- 0 140 - 500']),
    ], ['fast' => true, 'alias' => ['GTT', 'Glucose tolerance test', 'OGTT 75g', 'Sugar tolerance'], 'prep' => '8-12 h fasting after 3 days of unrestricted carbohydrate diet; 75 g anhydrous glucose in 250-300 mL water; remain seated, no smoking. Non-pregnant adults: only the fasting and 2-hour values are interpreted; the 1-hour value has no diagnostic limit outside pregnancy (use OGTT-GDM in pregnancy).']),
    T('OGTT-GDM', 'OGTT in Pregnancy (GDM, 75 g, 0/1/2 hr)', 'CHEM-GLU', 'PLS', 'FLU', 4, [
        N('GD0', 'Glucose Fasting', 'mg/dL', 0, ['F 12y- 0 92']), N('GD1', 'Glucose 1 hour', 'mg/dL', 0, ['F 12y- 0 180']), N('GD2', 'Glucose 2 hour', 'mg/dL', 0, ['F 12y- 0 153']),
    ], ['sex' => 'female', 'fast' => true, 'alias' => ['GDM test', 'GTT pregnancy', 'Gestational diabetes OGTT'], 'prep' => '8-12 h fasting; 75 g glucose load (IADPSG/WHO). Any single abnormal value is diagnostic.']),
    T('GCT', 'Glucose Challenge Test (50 g, 1 hr)', 'CHEM-GLU', 'PLS', 'FLU', 4, [N('GCT1', 'Glucose 1 hour post 50 g', 'mg/dL', 0, ['F 12y- 0 140'])], ['sex' => 'female', 'alias' => ['GCT', 'GDM screening 50g']]),
    S('FRUCT', 'Fructosamine', 'CHEM-GLU', 'SER', 'SST', 24, 'umol/L', 0, ['A 18y- 205 285'], ['out' => true]),
    S('KETB', 'Beta-Hydroxybutyrate (Ketones)', 'CHEM-GLU', 'SER', 'SST', 6, 'mmol/L', 2, ['A 0d- 0.02 0.27 - 3.0'], ['alias' => ['BHB', 'Ketone bodies']]),
    S('CPEP', 'C-Peptide (Fasting)', 'ENDO-PAN', 'SER', 'SST', 48, 'ng/mL', 2, ['A 18y- 0.81 3.85'], ['fast' => true, 'alias' => ['C peptide'], 'method' => 'CLIA', 'out' => false, 'prep' => 'Fast for 8-10 hours (water allowed); the doctor may ask for a paired fasting glucose on the same sample.']),
    T('MALB', 'Urine Albumin / Creatinine Ratio (ACR, Spot Urine)', 'URS-URN', 'URN', 'URC', 6, [
        N('MALB-ALB', 'Urine Albumin', 'mg/L', 1, []), N('MALB-CRE', 'Urine Creatinine', 'mg/dL', 1, []),
        F('MALB', 'Albumin / Creatinine Ratio (ACR)', 'mg/g creat', 0, '[MALB-ALB]/[MALB-CRE]*100', ['A 18y- 0 30']),
    ], ['alias' => ['Urine microalbumin', 'ACR', 'Albumin creatinine ratio', 'Microalbuminuria', 'Microalbumin / ACR (Spot Urine)'], 'prep' => 'First-morning spot urine is preferred; the ratio corrects for urine concentration. Enter urine albumin (mg/L) and urine creatinine (mg/dL); the ratio is calculated in mg/g. A raised ratio needs confirmation on two of three samples within 3-6 months.']),

    // ---- Cardiac ----
    T('CARDIAC', 'Cardiac Enzymes Profile (CK, CK-MB, LDH, AST)', 'CHEM-CARD', 'SER', 'SST', 3, [
        N('CK', 'CPK (Total)', 'U/L', 0, $CK), N('CKMB', 'CK-MB (Activity)', 'U/L', 0, $CKMB), N('LDH', 'LDH', 'U/L', 0, $LDH), N('AST', 'AST (SGOT)', 'U/L', 0, $AST),
    ], ['alias' => ['Cardiac profile', 'Cardiac enzymes', 'Heart attack profile', 'CPK CKMB']]),
    S('TROPI', 'Troponin I (hs-cTnI, Quantitative)', 'CHEM-CARD', 'SER', 'SST', 2, 'ng/L', 1, $TNI, ['alias' => ['Trop I', 'Troponin', 'hs Troponin', 'Heart attack test'], 'method' => 'CLIA / ELFA', 'prep' => 'Serial sample at 0 and 3 hours (0/1-h or 0/3-h algorithm) as advised by clinician. Call-now policy: any result above the 99th percentile URL on the first sample.']),
    S('TROPT', 'Troponin T (hs-cTnT)', 'CHEM-CARD', 'SER', 'SST', 2, 'ng/L', 0, ['M 18y- 0 17 - 17', 'F 18y- 0 9 - 9'], ['alias' => ['Trop T', 'hs TnT'], 'method' => 'ECLIA (Roche hs-cTnT Gen 5 sex-specific 99th percentile; confirm against insert)', 'prep' => 'Call-now policy: any result above the 99th percentile URL on the first sample; serial 0/1-h or 0/3-h sampling as advised.']),
    Q('TROPQ', 'Troponin I (Rapid Qualitative Card)', 'CHEM-CARD', 'SER', 'SST', 1, ['Negative', '!Positive'], 'Negative', ['alias' => ['Troponin card', 'Trop I card'], 'prep' => 'A negative rapid card on a single early sample cannot exclude myocardial infarction; repeat or use quantitative hs-troponin.']),
    S('CK', 'CPK (Creatine Kinase, Total)', 'CHEM-CARD', 'SER', 'SST', 3, 'U/L', 0, $CK, ['alias' => ['CK', 'Creatine phosphokinase']]),
    S('CKMB', 'CK-MB (Activity, U/L)', 'CHEM-CARD', 'SER', 'SST', 3, 'U/L', 0, $CKMB, ['alias' => ['CKMB', 'CK MB']]),
    S('CKMBM', 'CK-MB Mass (ng/mL)', 'CHEM-CARD', 'SER', 'SST', 3, 'ng/mL', 1, ['A 18y- 0 5.0'], ['alias' => ['CK-MB mass', 'CKMB mass', 'CK MB ng/mL'], 'method' => 'CLIA / ECLIA (mass)', 'prep' => 'Mass assay (ng/mL) - do not compare with the activity assay (U/L).']),
    S('LDH', 'LDH (Lactate Dehydrogenase)', 'CHEM-CARD', 'SER', 'SST', 4, 'U/L', 0, $LDH, ['alias' => ['LDH', 'Lactate dehydrogenase']]),
    S('PROBNP', 'NT-proBNP', 'CHEM-CARD', 'SER', 'SST', 6, 'pg/mL', 0, ['A 18y-75y 0 125', 'A 75y- 0 450'], ['alias' => ['NT pro BNP', 'NTproBNP'], 'prep' => 'N-terminal fragment: NOT interchangeable with BNP (test BNP), which is a different assay with different decision thresholds.']),
    S('MYO', 'Myoglobin', 'CHEM-CARD', 'SER', 'SST', 3, 'ng/mL', 0, ['M 18y- 28 72', 'F 18y- 25 58']),
    S('HSCRP', 'hs-CRP (Cardiac Risk)', 'CHEM-CARD', 'SER', 'SST', 6, 'mg/L', 2, ['A 18y- 0 3.0'], ['alias' => ['High sensitivity CRP', 'hsCRP']]),
    S('HCY', 'Homocysteine', 'CHEM-CARD', 'PLS', 'EDTA', 24, 'umol/L', 1, ['A 18y- 5 15'], ['alias' => ['Homocysteine level'], 'fast' => true, 'prep' => 'Fasting; separate plasma within 1 hour.']),

    // ---- Pancreatic ----
    S('AMY', 'Amylase', 'CHEM-PANC', 'SER', 'SST', 4, 'U/L', 0, $AMY, ['alias' => ['Serum amylase']]),
    S('LIP', 'Lipase', 'CHEM-PANC', 'SER', 'SST', 4, 'U/L', 0, $LIP, ['alias' => ['Serum lipase']]),
    T('PANC', 'Pancreatitis Profile (Amylase & Lipase)', 'CHEM-PANC', 'SER', 'SST', 4, [N('AMY', 'Amylase', 'U/L', 0, $AMY), N('LIP', 'Lipase', 'U/L', 0, $LIP)], ['alias' => ['Amylase lipase']]),

    // ---- Iron ----
    T('IRON', 'Iron Studies (Fe, TIBC, UIBC, TSAT)', 'CHEM-IRON', 'SER', 'SST', 6, [
        N('FE', 'Serum Iron', 'ug/dL', 0, $FE), N('TIBC', 'TIBC', 'ug/dL', 0, $TIBC), F('UIBC', 'UIBC', 'ug/dL', 0, '[TIBC]-[FE]', ['A 18y- 110 370']),
        F('TSAT', 'Transferrin Saturation', '%', 0, '[FE]/[TIBC]*100', ['A 18y- 20 50']),
    ], ['alias' => ['Iron profile', 'Iron TIBC', 'Fe TIBC', 'Iron studies'], 'fast' => true, 'prep' => 'Morning fasting sample preferred (diurnal variation); stop iron supplements 24-48 h.']),
    S('FE', 'Serum Iron', 'CHEM-IRON', 'SER', 'SST', 6, 'ug/dL', 0, $FE, ['alias' => ['S. Iron', 'Serum iron level'], 'fast' => true, 'prep' => 'Fast for 8-12 hours (water allowed) and give a morning sample (serum iron varies through the day). Stop iron tablets for 24-48 hours before the test unless the doctor advises otherwise.']),
    S('TIBC', 'TIBC (Total Iron Binding Capacity)', 'CHEM-IRON', 'SER', 'SST', 6, 'ug/dL', 0, $TIBC, ['alias' => ['Total iron binding capacity']]),
    S('FERR', 'Ferritin', 'CHEM-IRON', 'SER', 'SST', 8, 'ng/mL', 1, $FERR, ['alias' => ['Serum ferritin', 'Iron stores'], 'method' => 'CLIA / ELFA']),
    S('TRF', 'Transferrin', 'CHEM-IRON', 'SER', 'SST', 24, 'mg/dL', 0, ['A 18y- 200 360']),

    // ---- Vitamins ----
    S('B12', 'Vitamin B12 (Cyanocobalamin)', 'CHEM-VIT', 'SER', 'SST', 8, 'pg/mL', 0, $B12, ['alias' => ['B12', 'Cobalamin', 'Vit B12'], 'method' => 'CLIA / ECLIA']),
    S('FOLATE', 'Folate (Folic Acid, Serum)', 'CHEM-VIT', 'SER', 'SST', 8, 'ng/mL', 1, $FOL, ['alias' => ['Folic acid', 'Vit B9', 'Serum folate'], 'method' => 'CLIA / ECLIA']),
    S('VITD', 'Vitamin D, 25-Hydroxy (Total)', 'CHEM-VIT', 'SER', 'SST', 12, 'ng/mL', 1, $VITD, ['alias' => ['Vit D', '25 OH Vit D', 'Vitamin D3', 'D3', '25-hydroxy cholecalciferol'], 'method' => 'CLIA / ECLIA']),
    S('VITA', 'Vitamin A (Retinol)', 'CHEM-VIT', 'SER', 'PLN', 96, 'ug/dL', 1, ['A 18y- 30 80'], ['out' => true, 'prep' => 'Fasting; protect from light.']),
    S('VITE', 'Vitamin E (Alpha-tocopherol)', 'CHEM-VIT', 'SER', 'PLN', 96, 'mg/L', 1, ['A 18y- 5.5 17'], ['out' => true]),
    S('VITB1', 'Vitamin B1 (Thiamine)', 'CHEM-VIT', 'WB', 'EDTA', 120, 'nmol/L', 0, ['A 18y- 70 180'], ['out' => true]),
    S('VITC', 'Vitamin C (Ascorbic acid)', 'CHEM-VIT', 'PLS', 'HEP', 120, 'mg/dL', 2, ['A 18y- 0.4 2.0'], ['out' => true]),

    // ---- General chemistry ----
    S('CRPQ', 'C-Reactive Protein (CRP, Quantitative)', 'CHEM-MISC', 'SER', 'SST', 6, 'mg/L', 1, ['A 0d- 0 6.0'], ['alias' => ['CRP quantitative', 'CRP mg/L', 'C reactive protein quantitative'], 'method' => 'Immunoturbidimetry']),
    S('PCT', 'Procalcitonin', 'CHEM-MISC', 'SER', 'SST', 6, 'ng/mL', 2, ['A 0d- 0 0.5 - 10'], ['alias' => ['PCT', 'Sepsis marker']]),
    S('LACT', 'Lactate (Blood)', 'CHEM-MISC', 'PLS', 'FLU', 2, 'mmol/L', 1, ['A 0d- 0.5 2.2 - 4.0'], ['alias' => ['Lactic acid'], 'prep' => 'Transport on ice, no tourniquet, analyse within 15 minutes.']),
    S('OSMS', 'Serum Osmolality', 'CHEM-MISC', 'SER', 'SST', 6, 'mOsm/kg', 0, ['A 0d- 275 295 250 320']),
    S('ADA-PL', 'ADA - Pleural / Ascitic / Pericardial Fluid', 'CHEM-MISC', 'FLD', 'SCN', 24, 'U/L', 1, ['A 0d- 0 40'], ['alias' => ['Pleural ADA', 'Ascitic ADA'], 'prep' => 'Values > 40 U/L support tuberculous effusion.']),
    S('ADA-CSF', 'ADA - Cerebrospinal Fluid', 'CHEM-MISC', 'CSF', 'SCN', 24, 'U/L', 1, ['A 0d- 0 10'], ['alias' => ['CSF ADA'], 'prep' => 'Values > 10 U/L support tuberculous meningitis.']),
    T('SPEP', 'Serum Protein Electrophoresis', 'CHEM-MISC', 'SER', 'SST', 72, [
        N('SP-TP', 'Total Protein (reference)', 'g/dL', 1, ['A 18y- 6.4 8.3']), N('SP-ALB', 'Albumin', 'g/dL', 2, ['A 18y- 3.5 5.0']), N('SP-A1', 'Alpha-1 Globulin', 'g/dL', 2, ['A 18y- 0.1 0.4']), N('SP-A2', 'Alpha-2 Globulin', 'g/dL', 2, ['A 18y- 0.4 0.9']),
        N('SP-B', 'Beta Globulin', 'g/dL', 2, ['A 18y- 0.6 1.1']), N('SP-G', 'Gamma Globulin', 'g/dL', 2, ['A 18y- 0.7 1.6']), F('SP-SUM', 'Sum of Fractions (must equal Total Protein)', 'g/dL', 2, '[SP-ALB]+[SP-A1]+[SP-A2]+[SP-B]+[SP-G]', ['A 18y- 6.4 8.3']), X('SP-M', 'M-Band'), X('SP-I', 'Interpretation'),
    ], ['alias' => ['SPEP', 'Protein electrophoresis', 'M band', 'Myeloma screen'], 'out' => true]),
    S('PHENYT', 'Phenytoin (Dilantin) Level', 'CHEM-MISC', 'SER', 'PLN', 24, 'ug/mL', 1, ['A 0d- 10 20 - 30'], ['alias' => ['Epanutin level'], 'prep' => 'Trough sample before next dose.']),
    S('VALP', 'Valproic Acid Level', 'CHEM-MISC', 'SER', 'PLN', 24, 'ug/mL', 0, ['A 0d- 50 100 - 150'], ['alias' => ['Epival level'], 'prep' => 'Trough sample before next dose.']),
    S('CARBAM', 'Carbamazepine Level', 'CHEM-MISC', 'SER', 'PLN', 24, 'ug/mL', 1, ['A 0d- 4 12 - 15'], ['alias' => ['Tegretol level'], 'prep' => 'Trough sample before next dose.']),
    S('DIGOX', 'Digoxin Level', 'CHEM-MISC', 'SER', 'PLN', 24, 'ng/mL', 2, ['A 0d- 0.8 2.0 - 2.5'], ['alias' => ['Digoxin'], 'prep' => 'Collect at least 6-8 hours after last dose. Heart-failure target is 0.5-0.9 ng/mL (0.8-2.0 is the older arrhythmia range); toxicity above 2.0-2.5.']),
    S('CYCLO', 'Cyclosporine (C0 Trough)', 'CHEM-MISC', 'WB', 'EDTA', 48, 'ng/mL', 0, ['A 18y- 100 400'], ['out' => true, 'alias' => ['Cyclosporin', 'CsA level', 'Neoral level'], 'prep' => 'C0 trough (pre-dose) sample in EDTA whole blood; target depends on organ and time since transplant.']),
    S('TACRO', 'Tacrolimus (FK506) Trough', 'CHEM-MISC', 'WB', 'EDTA', 48, 'ng/mL', 1, ['A 18y- 5 15 - 25'], ['out' => true, 'alias' => ['FK506', 'Tacrolimus level', 'Prograf level', 'Tacrolimus'], 'prep' => 'Trough (pre-dose) EDTA whole blood. Target depends on organ and time post-transplant (early renal 8-12, late 5-8 ng/mL).']),
    S('VANCO', 'Vancomycin Level', 'CHEM-MISC', 'SER', 'PLN', 24, 'ug/mL', 1, ['A 0d- 10 20 - 40'], ['alias' => ['Vancomycin trough', 'Vancomycin'], 'prep' => 'Trough sample within 30 min before the next dose. Serious infections target 15-20 ug/mL (or AUC-guided dosing).']),
    T('GENTA', 'Gentamicin Level (Trough / Peak)', 'CHEM-MISC', 'SER', 'PLN', 24, [
        N('GENTAT', 'Gentamicin Trough', 'ug/mL', 1, ['A 0d- 0 2.0 - 4.0']), N('GENTAP', 'Gentamicin Peak', 'ug/mL', 1, ['A 0d- 5 10 - 12']),
    ], ['alias' => ['Gentamicin', 'Gentamycin level']]),
    T('AMIKA', 'Amikacin Level (Trough / Peak)', 'CHEM-MISC', 'SER', 'PLN', 24, [
        N('AMIKAT', 'Amikacin Trough', 'ug/mL', 1, ['A 0d- 0 10 - 15']), N('AMIKAP', 'Amikacin Peak', 'ug/mL', 1, ['A 0d- 20 35 - 40']),
    ], ['alias' => ['Amikacin', 'Amikacin trough']]),
    S('PHENOB', 'Phenobarbitone (Phenobarbital) Level', 'CHEM-MISC', 'SER', 'PLN', 24, 'ug/mL', 1, ['A 0d- 15 40 - 60'], ['alias' => ['Phenobarbital level', 'Phenobarbitone', 'Luminal level'], 'prep' => 'Trough sample before next dose.']),

    // ---- Added after domain review (section E) ----
    S('DBIL', 'Bilirubin Direct', 'CHEM-LFT', 'SER', 'SST', 4, 'mg/dL', 2, $BILD, ['alias' => ['Direct bilirubin', 'D. Bilirubin', 'Conjugated bilirubin']]),
    T('IBIL', 'Bilirubin Indirect (Total, Direct & Calculated Indirect)', 'CHEM-LFT', 'SER', 'SST', 4, [
        N('TBIL', 'Bilirubin Total', 'mg/dL', 2, $BILT), N('DBIL', 'Bilirubin Direct', 'mg/dL', 2, $BILD), F('IBIL', 'Bilirubin Indirect', 'mg/dL', 2, '[TBIL]-[DBIL]', $BILI),
    ], ['alias' => ['Indirect bilirubin', 'I. Bilirubin', 'Unconjugated bilirubin']]),
    T('NBIL', 'Neonatal Bilirubin (Age-in-Hours Nomogram)', 'CHEM-LFT', 'SER', 'SST', 2, [
        N('NB-AGEH', 'Age at Sampling', 'hours', 0, []),
        N('NB-TBIL', 'Bilirubin Total', 'mg/dL', 2, ['A 0d-28d - - - 15|Interpret on hour-specific (Bhutani) nomogram; call > 15 mg/dL']),
        N('NB-DBIL', 'Bilirubin Direct', 'mg/dL', 2, ['A 0d-28d 0.0 1.0']),
        F('NB-IBIL', 'Bilirubin Indirect', 'mg/dL', 2, '[NB-TBIL]-[NB-DBIL]', ['A 0d-28d 0.1 11.0']),
        X('NB-RISK', 'Risk Zone / Phototherapy Threshold'),
    ], ['alias' => ['Neonatal jaundice bilirubin', 'Baby bilirubin', 'Newborn bilirubin', 'Neonatal jaundice test'], 'prep' => 'Record exact age in hours at sampling; protect sample from light. Direct bilirubin > 1.0 mg/dL (or > 20% of total) = cholestasis - urgent referral (biliary atresia).']),
    S('BILEAC', 'Serum Bile Acids (Total)', 'CHEM-LFT', 'SER', 'SST', 24, 'umol/L', 1, ['A 0d- 0 10 - 40'], ['fast' => true, 'out' => true, 'alias' => ['Bile acids', 'Fasting bile acids', 'Obstetric cholestasis test', 'ICP bile acids'], 'prep' => 'Fasting sample. In pregnancy: > 10 umol/L supports intrahepatic cholestasis; >= 40 umol/L is severe disease (call).']),
    S('A1AT', 'Alpha-1 Antitrypsin', 'CHEM-MISC', 'SER', 'SST', 48, 'mg/dL', 0, ['A 18y- 90 200'], ['out' => true, 'alias' => ['Alpha 1 antitrypsin', 'AAT', 'AAT level']]),
    S('IL6', 'Interleukin-6 (IL-6)', 'CHEM-MISC', 'SER', 'SST', 48, 'pg/mL', 1, ['A 0d- 0 7.0'], ['out' => true, 'alias' => ['IL6', 'Interleukin 6']]),
    S('ALDOLASE', 'Aldolase', 'CHEM-MISC', 'SER', 'SST', 72, 'U/L', 1, ['A 18y- 1.0 7.5'], ['out' => true]),
    S('PREALB', 'Prealbumin (Transthyretin)', 'CHEM-MISC', 'SER', 'SST', 48, 'mg/dL', 0, ['A 18y- 20 40'], ['out' => true, 'alias' => ['Transthyretin']]),
    S('SELEN', 'Selenium (Serum)', 'CHEM-ELEC', 'SER', 'PLN', 120, 'ug/L', 0, ['A 18y- 70 150'], ['out' => true, 'alias' => ['Se', 'Serum selenium'], 'prep' => 'Use trace-element free (plain, no gel) tube.']),
    S('VITB6', 'Vitamin B6 (Pyridoxal Phosphate)', 'CHEM-VIT', 'PLS', 'EDTA', 120, 'nmol/L', 0, ['A 18y- 20 125'], ['out' => true, 'alias' => ['Vit B6', 'Pyridoxine', 'PLP'], 'prep' => 'Fasting; protect from light.']),
    S('VITK', 'Vitamin K1 (Phylloquinone)', 'CHEM-VIT', 'SER', 'PLN', 120, 'ng/mL', 2, ['A 18y- 0.2 3.2'], ['out' => true, 'alias' => ['Vit K', 'Phylloquinone'], 'fast' => true, 'prep' => 'Fasting; protect from light.']),
    S('CARNIT', 'Carnitine (Free, Plasma)', 'CHEM-MISC', 'PLS', 'HEP', 120, 'umol/L', 0, ['A 18y- 25 65'], ['out' => true, 'alias' => ['Free carnitine', 'L-carnitine']]),
    T('AMINOA', 'Plasma Amino Acid Profile (Quantitative)', 'CHEM-MISC', 'PLS', 'HEP', 240, [X('AA-RES', 'Amino Acid Results'), X('AA-INT', 'Interpretation')], ['out' => true, 'fast' => true, 'alias' => ['Amino acids', 'Amino acid chromatography', 'Metabolic screen amino acids'], 'prep' => 'Fasting; deproteinise / freeze plasma immediately.']),
    T('NBS', 'Newborn Metabolic Screen (Dried Blood Spot)', 'CHEM-MISC', 'DBS', 'DBC', 120, [
        X('NBS-TSH', 'Neonatal TSH (Congenital Hypothyroidism)'), X('NBS-PKU', 'Phenylalanine (PKU)'), X('NBS-17', '17-OH Progesterone (CAH)'), X('NBS-G6', 'G6PD Status'), X('NBS-INT', 'Interpretation'),
    ], ['out' => true, 'alias' => ['Newborn screening', 'Neonatal screening', 'Heel prick test', 'Guthrie test', 'Baby metabolic screen'], 'prep' => 'Heel-prick onto filter card at 48-72 hours of life (not before 24 hours); air-dry 3 hours; do not stack wet cards. Preterm, NICU, TPN-fed or transfused neonates: repeat at 7-14 days. Any abnormal result is a call-back result.']),

    // ---- ABG ----
    T('ABG', 'Arterial Blood Gases (ABG) with Electrolytes & Lactate', 'CHEM-ABG', 'ABG', 'ABGS', 1, [
        N('PH', 'pH', null, 2, ['A 0d- 7.35 7.45 7.20 7.60']), N('PCO2', 'pCO2', 'mmHg', 1, ['A 0d- 35 45 20 60']), N('PO2', 'pO2', 'mmHg', 1, ['A 0d- 80 100 40 -']),
        N('ABGHCO3', 'HCO3 (Actual)', 'mmol/L', 1, ['A 0d- 22 26 10 40']), N('BE', 'Base Excess', 'mmol/L', 1, ['A 0d- -2 2 -10 10']), N('SAO2', 'SaO2', '%', 1, ['A 0d- 95 100 75 -']),
        N('ABGNA', 'Sodium', 'mmol/L', 0, $NA), N('ABGK', 'Potassium', 'mmol/L', 1, $K), N('ABGCAI', 'Ionized Calcium', 'mmol/L', 2, ['A 0d- 1.12 1.32 0.8 1.6']), N('ABGLAC', 'Lactate', 'mmol/L', 1, ['A 0d- 0.5 2.2 - 4.0']),
        N('FIO2', 'FiO2', '%', 0, []), N('TEMP', 'Patient Temperature', 'C', 1, []),
    ], ['alias' => ['ABG', 'Blood gases', 'Arterial blood gas', 'ABGs'], 'method' => 'Blood gas analyser (potentiometry / co-oximetry)', 'prep' => 'Heparinised syringe, air-free, on ice if not analysed within 15 min. Record FiO2 and temperature.']),
    T('VBG', 'Venous Blood Gases (VBG)', 'CHEM-ABG', 'WB', 'ABGS', 1, [
        N('VPH', 'pH', null, 2, ['A 0d- 7.31 7.41 7.15 7.55']), N('VPCO2', 'pCO2', 'mmHg', 1, ['A 0d- 41 51 - 70']), N('VHCO3', 'HCO3', 'mmol/L', 1, ['A 0d- 22 29 10 40']), N('VBE', 'Base Excess', 'mmol/L', 1, ['A 0d- -2 3']),
    ], ['alias' => ['VBG', 'Venous gas']]),
];
