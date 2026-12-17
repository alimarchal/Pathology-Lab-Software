<?php

require_once __DIR__.'/_dsl.php';

$cit = 'Citrate tube filled to the mark (9:1 blood to anticoagulant); deliver within 2 hours, double-spun plasma if frozen.';

return [
    // ---- blood bank / transfusion
    T('IHA', 'ABO Isohaemagglutinin Titre (Anti-A / Anti-B)', 'HEM-BG', 'SER', 'SST', 24, [X('IHA-A', 'Anti-A Titre'), X('IHA-B', 'Anti-B Titre')],
        ['alias' => ['Anti A Titre', 'Anti B Titre', 'Isohemagglutinin titre', 'IHA titre'], 'method' => 'Tube titration', 'gap' => ['IHA'], 'prep' => 'Used for ABO-incompatible transplant work-up; report the highest dilution with 1+ agglutination.']),
    T('ASUBGRO', 'A Subtyping (A1 / A2)', 'HEM-BG', 'WB', 'EDTA', 24, [O('ASUB-R', 'A Subgroup', ['A1', 'A2', '!Other A subgroup', 'Not applicable (not group A / AB)'])],
        ['alias' => ['A1 A2 typing', 'Dolichos biflorus typing'], 'method' => 'Anti-A1 lectin agglutination', 'gap' => ['ASUBGRO']]),
    T('REDCELPH', 'Red Cell Phenotyping (Extended Rh / Kell / Duffy / Kidd)', 'HEM-BG', 'WB', 'EDTA', 72, [X('RCP-R', 'Phenotype'), X('RCP-C', 'Comment')],
        ['alias' => ['Rh phenotype', 'Extended red cell phenotype', 'Kell typing'], 'out' => true, 'gap' => ['REDCELPH'], 'prep' => 'Pre-transfusion sample preferred; recent transfusion invalidates the result.']),
    T('ANTIDTIT', 'Anti-D Antibody Titre (Rh Antibody Quantitation, Pregnancy)', 'HEM-BG', 'SER', 'PLN', 24, [N('ADT-T', 'Anti-D Titre (reciprocal, e.g. 16 = 1:16)', 'titre', 0, ['A 12y- - - - -|Critical titre is lab-defined (commonly 16 or higher in a Rh-negative woman): telephone the obstetrician and record the call']), X('ADT-M', 'Method (tube / gel) and Comment')],
        ['alias' => ['Rh Antibody Titre', 'Anti-D titre', 'Rh antibody quantitation'], 'sex' => 'female', 'method' => 'Tube / gel titration', 'prep' => 'Serum (or EDTA plasma) with the previous titre and the gestational age; a rising titre or a titre at the critical level needs urgent obstetric referral. The qualitative antibody screen is ICT.']),
    // ---- analyser / optional CBC-type parameters offered as single orderable tests
    ASY('IPF', 'Immature Platelet Fraction (IPF)', 'HEM-CBC', 'WB', 'EDTA', 4, '%', 1, ['alias' => ['Immature platelet fraction'], 'method' => 'Fluorescence flow cytometry (analyser-specific)', 'gap' => ['IPF'], 'prep' => 'Analyser-specific parameter; EDTA sample within 6 hours.']),
    ASY('RETHE', 'Reticulocyte Haemoglobin Content (Ret-He / CHr)', 'HEM-CBC', 'WB', 'EDTA', 4, 'pg', 1, ['alias' => ['Ret-He', 'Reticulocyte hemoglobin', 'CHr'], 'method' => 'Fluorescence flow cytometry (analyser-specific)', 'gap' => ['RET-HE'], 'prep' => 'Early marker of iron-restricted erythropoiesis; analyser-specific.']),
    S('NRBC', 'Nucleated Red Blood Cells (NRBC)', 'HEM-CBC', 'WB', 'EDTA', 4, '/100 WBC', 0, ['A 28d- 0 0'], ['alias' => ['Nucleated Rbcs', 'NRBC count', 'nRBC'], 'gap' => ['NUCRBC'], 'prep' => 'Reported per 100 leukocytes; any NRBC in an adult after the neonatal period is abnormal. When NRBC are present the WBC count must be corrected for them.']),
    S('RBCC', 'RBC Count only', 'HEM-CBC', 'WB', 'EDTA', 2, '10^12/L', 2, ['A 0d-28d 4.0 6.6', 'A 28d-6m 3.1 4.5', 'A 6m-6y 3.9 5.3', 'A 6y-18y 4.0 5.2', 'M 18y- 4.5 5.9', 'F 18y- 3.8 5.2'], ['alias' => ['Total RBC', 'Red Blood Cell', 'Red cell count', 'RBC count']]),
    // ---- coagulation
    ASY('FACV', 'Factor V Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['out' => true, 'alias' => ['Factor 5', 'Factor V level'], 'method' => 'One-stage clotting assay', 'gap' => ['FACV'], 'prep' => $cit]),
    ASY('FACX', 'Factor X Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['out' => true, 'alias' => ['Factor 10', 'Factor X level'], 'method' => 'One-stage clotting assay', 'gap' => ['FACX'], 'prep' => $cit]),
    ASY('FACII', 'Factor II (Prothrombin) Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['out' => true, 'alias' => ['Factor 2', 'Factor II level'], 'method' => 'One-stage clotting assay', 'gap' => ['FACII'], 'prep' => $cit]),
    ASY('ADAMTS13', 'ADAMTS13 Activity', 'HEM-COAG', 'PLS', 'CIT', 168, '%', 0, ['out' => true, 'alias' => ['ADAMTS 13', 'TTP work-up'], 'gap' => ['ADA13ACT'], 'prep' => 'Draw BEFORE plasma exchange; citrate plasma frozen. Suspected TTP is an emergency: treatment must NOT wait for this result (turnaround is days).']),
    ASY('FVIIIINH', 'Factor VIII Inhibitor (Bethesda Assay, Quantitative)', 'HEM-COAG', 'PLS', 'CIT', 96, 'BU', 1, ['out' => true, 'alias' => ['Bethesda assay', 'Nijmegen-Bethesda', 'FVIII inhibitor titre'], 'gap' => ['BAFVIQ'], 'prep' => $cit]),
    T('PLTAGG', 'Platelet Aggregation Study (with History)', 'HEM-COAG', 'WB', 'CIT', 48, [X('PAG-R', 'Agonist Responses (ADP / collagen / epinephrine / ristocetin / arachidonic acid)'), X('PAG-C', 'Interpretation')],
        ['alias' => ['Platelet aggregation', 'Aggregometry'], 'out' => false, 'gap' => ['PASH'], 'method' => 'Light transmission aggregometry', 'prep' => 'Drug history (aspirin, NSAIDs, clopidogrel) required; fresh sample at room temperature within 2 hours; do not refrigerate. NOT shippable: the patient must attend the performing centre for sampling.']),
    ASY('FDP', 'Fibrin Degradation Products (FDP)', 'HEM-COAG', 'PLS', 'CIT', 6, 'ug/mL', 1, ['alias' => ['FDP', 'Fibrin split products', 'FSP'], 'method' => 'Latex agglutination / immunoturbidimetry', 'prep' => 'Different assay from D-dimer; do not report one for the other.']),
    // ---- general haematology
    T('EOSCOU', 'Eosinophil Count (Urine Smear)', 'HEM-MISC', 'URN', 'URC', 6, [N('EOSCOU-P', 'Eosinophils', '%', 0, [])],
        ['alias' => ['Urine eosinophils', 'Eosinophil Count (Urine)'], 'gap' => ['EOSCOU'], 'method' => 'Stained smear microscopy', 'prep' => 'Fresh urine; differs from blood absolute eosinophil count (AEC). Sputum eosinophils are EOSSPT.']),
    T('EOSSPT', 'Eosinophil Count (Sputum Smear)', 'HEM-MISC', 'SPT', 'SPC', 6, [N('EOSSPT-P', 'Eosinophils', '%', 0, [])],
        ['alias' => ['Sputum eosinophils', 'Eosinophil Count (Sputum)'], 'method' => 'Stained smear microscopy', 'prep' => 'Fresh sputum in a sputum container (not a urine container); differs from blood absolute eosinophil count (AEC).']),
    Q('LECELL', 'LE Cell Preparation (historical)', 'HEM-MISC', 'WB', 'PLN', 24, ['Not seen', '!Seen'], 'Not seen', ['alias' => ['LE Cells', 'LE cell test'], 'gap' => ['LE'], 'prep' => 'Obsolete test replaced by ANA / anti-dsDNA; kept for referral requests only. Clotted blood.']),
    S('METHB', 'Methaemoglobin (MetHb)', 'CHEM-ABG', 'WB', 'HEP', 2, '%', 1, ['A 0d- 0 1.5'], ['out' => false, 'alias' => ['Methemoglobin', 'MetHb level'], 'gap' => ['METHAEMO'], 'method' => 'Co-oximetry', 'prep' => 'Heparinised sample analysed IMMEDIATELY on the blood-gas co-oximeter (follow the analyser IFU; not shippable); cyanosis not responding to oxygen. Treatment threshold is clinical: a markedly raised MetHb is a critical call per laboratory policy (limits are lab-defined).']),
    T('FLOWPNH', 'Flow Cytometry - PNH Clone (FLAER / CD59 / CD55 / CD24)', 'HEM-MISC', 'WB', 'EDTA', 72, [X('PNH-GR', 'PNH Clone Size - Granulocytes (%)'), X('PNH-MO', 'PNH Clone Size - Monocytes (%)'), X('PNH-RBC', 'PNH Clone Size - Red Cells (Type II / III, %)'), X('PNH-C', 'Interpretation')],
        ['alias' => ['Flowcytometry for Paroxysmal Nocturnal Hemoglobinuria (PNH)', 'PNH flow cytometry', 'PNH clone'], 'out' => true, 'method' => 'Flow cytometry (high-sensitivity)', 'prep' => 'EDTA blood within 48 hours at room temperature; avoid recent transfusion for the red-cell clone; replaces the Ham / sucrose lysis screen.']),
];
