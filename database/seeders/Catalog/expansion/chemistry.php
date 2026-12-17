<?php

require_once __DIR__.'/_dsl.php';

$tdm = 'Trough sample immediately before the next dose at steady state (at least 5 half-lives after a dose change; state dose time and sample time); therapeutic range depends on indication, co-medication, time since transplant and assay. Plain (red-top, no gel) tube or EDTA as the assay requires: separator gel adsorbs some drugs.';
$ins = 'Per manufacturer insert / lab-established range';
$gtt = fn (string $c, string $n, int $hi, string $note) => N($c, $n, 'mg/dL', 0, ["A 18y- - $hi|$note"]);

return [
    // ---- diabetes & glucose
    S('GS', 'Glucose by Strip (Point-of-care Glucometer)', 'CHEM-GLU', 'WB', 'CAP', 1, 'mg/dL', 0, ['A 18y- - - - -|Non-diabetic adult: fasting 70-99 mg/dL, random below 140 mg/dL. Confirm abnormal strip results on a lab analyser'],
        ['alias' => ['Rapid blood glucose', 'Glucometer', 'Finger prick sugar', 'Rapid blood glucose testing', 'Rapid blood glucose testing (Strip method) with vitals monitoring'], 'method' => 'Electrochemical strip (glucose oxidase / dehydrogenase)', 'gap' => ['GS'],
            'prep' => 'Capillary finger-prick; screening / monitoring only, not for diagnosis of diabetes. Not valid in shock, severe anaemia or polycythaemia.']),
    T('GLUT', 'Glucose - Timed Sample (Pre / Post Meal)', 'CHEM-GLU', 'PLS', 'FLU', 4, [X('GLUT-T', 'Sampling Time (e.g. pre-lunch, post-dinner)'), N('GLUT', 'Glucose', 'mg/dL', 0, [])],
        ['alias' => ['Glucose (Post Dinner)', 'Glucose (Post Lunch)', 'Glucose (Pre Dinner)', 'Glucose (Pre Lunch)', 'Glucose Random 1 Hr', 'Timed glucose'], 'method' => 'Hexokinase / GOD-POD', 'prep' => 'Record the exact time of the meal and of sampling; no universal reference range for timed samples.']),
    T('GTT100', 'Oral Glucose Tolerance Test - 100 g (3-hour, Pregnancy)', 'CHEM-GLU', 'PLS', 'FLU', 6, [
        $gtt('GTT100-0', 'Glucose Fasting', 94, 'Abnormal at or above 95 mg/dL (Carpenter-Coustan thresholds)'), $gtt('GTT100-1', 'Glucose 1 hr', 179, 'Abnormal at or above 180 mg/dL'),
        $gtt('GTT100-2', 'Glucose 2 hr', 154, 'Abnormal at or above 155 mg/dL'), $gtt('GTT100-3', 'Glucose 3 hr', 139, 'Abnormal at or above 140 mg/dL'),
    ], ['alias' => ['Oral GTT with 100 gm Glucose', 'GTT 100 g', '3 hour GTT'], 'fast' => true, 'sex' => 'female', 'gap' => ['GTT100'], 'method' => 'Hexokinase / GOD-POD',
        'prep' => '8-14 hours fasting after 3 days of unrestricted carbohydrate intake; 100 g glucose; two or more abnormal values = GDM (two-step approach). Thresholds shown are Carpenter-Coustan (95/180/155/140); the older NDDG thresholds (105/190/165/145) are an alternative the laboratory may use. Adolescent pregnancy: same thresholds, confirm with the obstetrician.']),
    T('OGTT-INS', 'OGTT with Insulin (75 g, Glucose and Insulin 0 / 60 / 120 min)', 'ENDO-DYN', 'PLS', 'FLU', 8, [
        N('OGI-G0', 'Glucose Fasting', 'mg/dL', 0, AR('Interpret with the OGTT diagnostic criteria (fasting 70-99 mg/dL, 2-hour below 140 mg/dL)')), N('OGI-G60', 'Glucose 60 min', 'mg/dL', 0, []), N('OGI-G120', 'Glucose 120 min', 'mg/dL', 0, AR('Interpret with the OGTT diagnostic criteria (2-hour below 140 mg/dL)')),
        N('OGI-I0', 'Insulin Fasting', 'uIU/mL', 1, AR($ins)), N('OGI-I60', 'Insulin 60 min', 'uIU/mL', 1, AR($ins)), N('OGI-I120', 'Insulin 120 min', 'uIU/mL', 1, AR($ins)),
        F('OGI-HOMA', 'HOMA-IR (fasting)', null, 2, '[OGI-G0]*[OGI-I0]/405', ['A 18y- - - - -|Cut-off is population and assay specific; use the lab-established value']),
    ], ['alias' => ['Insulin Resistance Test (After 75 Grams Glucose)', 'Insulin Resistance Test (75 gram glucose)', 'OGTT with insulin levels', 'Insulin response OGTT'], 'fast' => true, 'method' => 'Hexokinase + CLIA (insulin)',
        'prep' => '8-12 hours fasting; 75 g anhydrous glucose in 250-300 mL water; seated and no smoking during the test; TWO tubes at every time point: fluoride (grey) for glucose and a separate SST (gold) for insulin, separated promptly; glucose is never run on an unseparated SST (glycolysis lowers it). Do not co-order INSTIME (same insulin 0 / 60 / 120 min).']),
    // ---- calculated indices
    T('CCA', 'Corrected Calcium (Albumin-adjusted)', 'CHEM-ELEC', 'SER', 'SST', 4, [
        N('CCA-CA', 'Calcium (Total)', 'mg/dL', 1, []), N('CCA-ALB', 'Albumin', 'g/dL', 1, []),
        F('CCA-R', 'Corrected Calcium', 'mg/dL', 1, '[CCA-CA]+0.8*(4-[CCA-ALB])', ['A 18y- 8.6 10.2']),
    ], ['alias' => ['Serum Calcium (Corrected)', 'Adjusted calcium', 'Albumin-corrected calcium'], 'gap' => ['CCA'], 'prep' => 'Albumin-adjusted estimate; unreliable in severe hypoalbuminaemia, acidosis, paraproteinaemia and in hospital / critical-care patients - ionised calcium preferred. Albumin MUST be entered in g/dL (a value of 35 means g/L: convert first). Critical calls are made on the MEASURED or ionised calcium, never on this corrected value.']),
    T('BUNCR', 'BUN / Creatinine Ratio (Serum)', 'CHEM-RFT', 'SER', 'SST', 4, [
        N('BCR-UREA', 'Blood Urea', 'mg/dL', 0, []), N('BCR-CRE', 'Serum Creatinine', 'mg/dL', 2, []), F('BCR-BUN', 'BUN', 'mg/dL', 1, '[BCR-UREA]/2.14', []),
        F('BUNCR-R', 'BUN / Creatinine Ratio', null, 1, '[BCR-BUN]/[BCR-CRE]', ['A 18y- 10 20']),
    ], ['alias' => ['BUN/Creatinine ratio'], 'prep' => 'Ratio of BUN (urea / 2.14) to creatinine; a urea / creatinine ratio has a different numeric scale (about 2.14 times higher).']),
    T('FIB4', 'FIB-4 Index (Liver Fibrosis)', 'CHEM-MISC', 'SER', 'SST', 8, [
        N('F4-AGE', 'Age', 'years', 0, []), N('F4-AST', 'AST', 'U/L', 0, []), N('F4-ALT', 'ALT', 'U/L', 0, []), N('F4-PLT', 'Platelet Count', '10^9/L', 0, []),
        F('FIB4-R', 'FIB-4 Index', null, 2, '[F4-AGE]*[F4-AST]/([F4-PLT]*sqrt([F4-ALT]))', ['A 18y- - 1.30|Below 1.30 low risk of advanced fibrosis; 1.30-2.67 indeterminate; above 2.67 high risk (validated for ages 35-65 y; from 65 y the lower cut-off is 2.0)']),
    ], ['alias' => ['FIB-4', 'Fibrosis-4 index'], 'gap' => ['FIB4'], 'prep' => 'Calculated automatically from age, AST, ALT and platelets (the square root of ALT is computed, never typed). Platelets MUST be entered in 10^9/L (150, not 150000 /cmm). Validated for ages 35-65 y; use age-adjusted cut-offs outside that range.']),
    T('APRI', 'APRI (AST-to-Platelet Ratio Index)', 'CHEM-MISC', 'SER', 'SST', 8, [
        N('APRI-AST', 'AST', 'U/L', 0, []), N('APRI-ULN', 'AST Upper Limit of Normal (lab)', 'U/L', 0, []), N('APRI-PLT', 'Platelet Count', '10^9/L', 0, []),
        F('APRI-R', 'APRI', null, 2, '[APRI-AST]/[APRI-ULN]*100/[APRI-PLT]', ['A 18y- - - - -|Cut-offs depend on aetiology (WHO 2015): above 0.5 (HBV) or 1.5 (HCV) suggests significant fibrosis; above 2.0 suggests cirrhosis. Use this laboratory\'s AST upper limit']),
    ], ['alias' => ['AST platelet ratio index']]),
    T('FSE', 'Fractional Excretion of Sodium (FENa)', 'CHEM-MISC', 'SER', 'SST', 6, [
        N('FSE-UNA', 'Urine Sodium', 'mmol/L', 0, []), N('FSE-SNA', 'Serum Sodium', 'mmol/L', 0, []), N('FSE-UCR', 'Urine Creatinine', 'mg/dL', 1, []), N('FSE-SCR', 'Serum Creatinine', 'mg/dL', 2, []),
        F('FSE-R', 'FENa', '%', 2, '[FSE-UNA]*[FSE-SCR]/([FSE-SNA]*[FSE-UCR])*100', ['A 18y- - 1|Below 1% suggests pre-renal azotaemia; above 2% suggests tubular injury. Unreliable on diuretics']),
    ], ['alias' => ['Fraction Excretion of Sodium', 'Fractional Excretion of Sodium', 'FENa'], 'gap' => ['FSE'], 'prep' => 'TWO specimens: serum (SST) AND a spot urine (URC), collected within the same hour. Unreliable in chronic kidney disease, on diuretics or after contrast; interpret in the acute-kidney-injury context.']),
    T('URECLE', 'Urea Clearance', 'CHEM-MISC', 'SER', 'SST', 8, [
        N('UC-UU', 'Urine Urea', 'mg/dL', 0, []), N('UC-VOL', 'Urine Volume (24 h)', 'mL/24h', 0, []), N('UC-SU', 'Serum Urea', 'mg/dL', 0, []),
        F('UC-R', 'Urea Clearance', 'mL/min', 1, '[UC-UU]*[UC-VOL]/1440/[UC-SU]', []),
    ], ['alias' => ['Urea Clearance Test'], 'gap' => ['URECLE'], 'prep' => 'TWO specimens: 24-hour urine (U24) plus a mid-collection serum sample (SST). Largely replaced by creatinine clearance / eGFR.']),
    // ---- cardiac
    S('BNP', 'BNP (B-type Natriuretic Peptide)', 'CHEM-CARD', 'PLS', 'EDTA', 6, 'pg/mL', 0, ['A 18y- - 100|Acute heart failure unlikely below 100 pg/mL; decision limits are assay-specific (check insert). Not interchangeable with NT-proBNP'],
        ['alias' => ['Brain natriuretic peptide', 'Plasma BNP', 'B type natriuretic peptide'], 'method' => 'CLIA / immunoassay (assay-specific)', 'prep' => 'EDTA plasma, analyse promptly or freeze. Different peptide and thresholds from NT-proBNP (PROBNP); sacubitril-valsartan raises BNP but not NT-proBNP.']),
    ASY('GAL3', 'Galectin-3', 'CHEM-CARD', 'SER', 'SST', 24, 'ng/mL', 1, ['alias' => ['Galectin 3'], 'out' => true, 'gap' => ['GAL3'], 'method' => 'Immunoassay']),
    // ---- vitamins & misc assays
    ASY('RCF', 'RBC Folate (Red Cell Folate)', 'CHEM-VIT', 'WB', 'EDTA', 72, 'ng/mL', 0, ['alias' => ['Red Cell Folic Acid (Whole Blood)', 'Red cell folate'], 'gap' => ['RCF'], 'out' => true, 'prep' => 'EDTA whole blood protected from light. Send a same-day CBC haematocrit with the request: the haematocrit-corrected RBC folate is calculated and reported by the referral laboratory.']),
    ASY('BIOTIN', 'Biotin (Vitamin B7)', 'CHEM-VIT', 'SER', 'SST', 168, 'ng/L', 0, ['alias' => ['Vitamin B7', 'Vitamin H'], 'out' => true, 'gap' => ['BIOVITB7']]),
    ASY('ACE', 'Angiotensin Converting Enzyme (ACE, Serum)', 'CHEM-MISC', 'SER', 'SST', 48, 'U/L', 0, ['alias' => ['Serum ACE', 'Sarcoidosis marker'], 'gap' => ['ACE'], 'method' => 'Kinetic colorimetric', 'prep' => 'Reduced by ACE-inhibitor therapy.']),
    SOT('PROC3', 'PRO-C3 (Type III Collagen Formation Marker)', 'CHEM-MISC', 'SER', 'SST', 336, ['gap' => ['PROC3']]),
    SOT('B2TRANS', 'Beta-2 Transferrin (CSF Leak Detection)', 'CHEM-MISC', 'FLD', 'SCN', 168, ['alias' => ['Beta 2 transferrin', 'CSF leak test'], 'gap' => ['BET2TRA'], 'method' => 'Immunofixation electrophoresis', 'prep' => 'Rhinorrhoea / otorrhoea fluid or CSF; keep cold and send promptly.']),
    SOT('PORPHB', 'Porphyrins - Blood / Plasma', 'CHEM-MISC', 'WB', 'HEP', 336, ['gap' => ['PORPHYRI'], 'alias' => ['Porphyrins Blood'], 'prep' => 'Protect from light at all times (foil-wrapped tube).']),
    SOT('PORPHU', 'Porphyrins - Urine', 'CHEM-MISC', 'URN', 'URC', 336, ['gap' => ['PORPHYRI'], 'alias' => ['Urine porphyrins', 'Porphyrin (UK)'], 'prep' => 'Random or 24-hour urine protected from light; refrigerate.']),
    SOT('PORPHS', 'Porphyrins - Stool', 'CHEM-MISC', 'STL', 'STC', 336, ['gap' => ['PORPHYRI'], 'alias' => ['Porphyrin (Stool)', 'Faecal porphyrins'], 'prep' => 'Random stool, protected from light, frozen.']),
    SOT('SOD', 'Superoxide Dismutase (SOD) Activity', 'CHEM-MISC', 'WB', 'HEP', 336, ['gap' => ['SUPDISIN'], 'alias' => ['Superoxide dismutase', 'SOD level']]),
    SOT('UORGACID', 'Urinary Organic Acids (GC-MS)', 'CHEM-MISC', 'URN', 'URC', 336, ['gap' => ['URIORGAC'], 'alias' => ['Urine organic acids', 'Organic acid profile', 'Urinary Organic Acid'], 'method' => 'GC-MS', 'prep' => 'First morning or random urine, frozen at once; note diet and drugs; used in suspected metabolic disease.']),
    T('UPEP', 'Urine Protein Electrophoresis (UPEP)', 'CHEM-MISC', 'URN24', 'U24', 72, [X('UPEP-R', 'Pattern / Fractions'), X('UPEP-C', 'Interpretation')],
        ['alias' => ['Urine Protein Electrophoresis', 'UPEP'], 'out' => true, 'method' => 'Agarose gel electrophoresis', 'prep' => '24-hour or concentrated random urine; pair with serum protein electrophoresis and immunofixation for paraprotein work-up.']),
    T('STONE', 'Renal Calculus (Stone) Analysis', 'CHEM-MISC', 'STONE', 'DRY', 72, [X('STN-COMP', 'Major Component'), X('STN-MIN', 'Minor Components'), X('STN-C', 'Comment')],
        ['alias' => ['Renal Stone Analysis', 'Stone for Chemical Analysis', 'Kidney stone analysis', 'Stone analysis'], 'gap' => ['STONE-R'], 'method' => 'FTIR spectroscopy / chemical analysis', 'prep' => 'Dry the stone and send in a dry clean container, not in formalin or saline; record size and site.']),
    // ---- therapeutic drug monitoring
    ASY('CYCLOC2', 'Cyclosporine (C2, 2-hour Post-dose)', 'CHEM-TDM', 'WB', 'EDTA', 48, 'ng/mL', 0, ['out' => true, 'alias' => ['C2 Monitoring (Whole Blood)', 'Cyclosporine C2', 'CsA C2 level'], 'prep' => 'EDTA whole blood drawn exactly 2 hours after the dose (strict timing); different target from the C0 trough (CYCLO).']),
    ASY('EVEROLIM', 'Everolimus Level (Trough)', 'CHEM-TDM', 'WB', 'EDTA', 72, 'ng/mL', 1, ['out' => true, 'alias' => ['Everolimus', 'Certican level', 'Afinitor level'], 'gap' => ['EVEROLIM'], 'prep' => $tdm]),
    ASY('FLECAINI', 'Flecainide Level', 'CHEM-TDM', 'SER', 'PLN', 72, 'ng/mL', 0, ['out' => true, 'alias' => ['Flecainide'], 'gap' => ['FLECAINI'], 'prep' => $tdm]),
    ASY('LAMOTRIG', 'Lamotrigine Level', 'CHEM-TDM', 'SER', 'PLN', 72, 'ug/mL', 1, ['out' => true, 'alias' => ['Lamotrigine', 'Lamictal level'], 'gap' => ['LAMOTRIG'], 'prep' => $tdm]),
    ASY('LEVETIR', 'Levetiracetam Level', 'CHEM-TDM', 'SER', 'PLN', 72, 'ug/mL', 1, ['out' => true, 'alias' => ['Levetiracetam', 'Keppra level'], 'gap' => ['KEPPRA'], 'prep' => $tdm]),
    ASY('SIROLIM', 'Sirolimus Level (Whole Blood, Trough)', 'CHEM-TDM', 'WB', 'EDTA', 72, 'ng/mL', 1, ['out' => true, 'alias' => ['Sirolimus', 'Rapamycin level', 'Rapamune level', 'Sirolimus (Whole Blood)'], 'gap' => ['SIRWHO'], 'prep' => $tdm]),
    T('NBSEXT', 'Newborn Screening - Extended (Metabolic MS/MS plus SCID / TREC)', 'CHEM-MISC', 'DBS', 'DBC', 168, [X('NBX-R', 'Result by Panel (amino acids, acylcarnitines, TSH, 17-OHP, biotinidase, G6PD, galactose, SCID / TREC)'), X('NBX-C', 'Interpretation / Recommendation')],
        ['alias' => ['NBS2 full with SCIDS', 'Newborn screening profile (NBS2)', 'Newborn screening with SCID'], 'out' => true, 'method' => 'Tandem mass spectrometry + fluorometric / PCR assays', 'prep' => 'Dried blood spot at 24-72 hours of life (before transfusion), filter card fully dried; the basic metabolic screen is NBS. Preterm, NICU, TPN-fed and transfused neonates: collect per the programme protocol and REPEAT at 7-14 days (TSH window, amino acids on TPN). Any abnormal panel result is a call-back (critical) result: telephone the paediatrician.']),
];
