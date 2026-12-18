<?php

require_once __DIR__.'/helpers.php';

// Shared age/sex bands (defined once; CBC, CBC-BASIC, single tests and DLC all use the same arrays - review B1/B2).
$HB = ['A 0d-28d 14.0 24.0 9 25', 'A 28d-6m 9.5 13.5 7 20', 'A 6m-6y 11.0 14.0 7 20', 'A 6y-12y 11.5 15.5 7 20',
    'M 12y-18y 13.0 16.0 7 20', 'F 12y-18y 12.0 15.5 7 20', 'M 18y- 13.0 17.0 7 20', 'F 18y- 12.0 15.0 7 20'];
$HCT = ['A 0d-28d 42 66 25 70', 'A 28d-6m 29 41 20 60', 'A 6m-6y 33 42 20 60', 'A 6y-12y 35 45 20 60',
    'M 12y-18y 38 49 20 60', 'F 12y-18y 36 46 20 60', 'M 18y- 40 52 20 60', 'F 18y- 36 46 20 60'];
$WBC = ['A 0d-28d 9.0 30.0 2.0 50', 'A 28d-1y 6.0 17.5 2.0 50', 'A 1y-6y 5.5 15.5 2.0 50', 'A 6y-12y 4.5 13.5 2.0 50', 'A 12y- 4.0 11.0 2.0 30'];
$PLT = ['A 0d- 150 450 20 1000'];
$NEUP = ['A 0d-28d 32 62', 'A 28d-1y 15 45', 'A 1y-6y 25 55', 'A 6y-18y 35 65', 'A 18y- 40 75'];
$LYMP = ['A 0d-28d 26 36', 'A 28d-1y 45 75', 'A 1y-6y 35 65', 'A 6y-18y 25 55', 'A 18y- 20 45'];
$MONP = ['A 0d- 2 10'];
$EOSP = ['A 0d- 1 6'];
$BASP = ['A 0d- 0 2'];
// absolute counts: ANC critical 0.5 applies to every age band
$NEUA = ['A 0d-28d 6.0 26.0 0.5 -', 'A 28d-1y 1.0 8.5 0.5 -', 'A 1y-6y 1.5 8.5 0.5 -', 'A 6y-18y 1.8 8.0 0.5 -', 'A 18y- 2.0 7.5 0.5 -'];
$LYMA = ['A 0d-28d 2.0 11.0', 'A 28d-1y 4.0 10.5', 'A 1y-6y 3.0 9.5', 'A 6y-18y 1.5 6.5', 'A 18y- 1.0 4.8'];
$MONA = ['A 0d-28d 0.4 3.1', 'A 28d-18y 0.2 1.3', 'A 18y- 0.2 1.0'];
$EOSA = ['A 0d-18y 0.0 0.7', 'A 18y- 0.0 0.5'];
$BASA = ['A 0d- 0.0 0.2'];

return [
    T('CBC', 'Complete Blood Count (CBC) with Differential', 'HEM-CBC', 'WB', 'EDTA', 4, [
        H('CBC-RBC', 'Red Cell Indices', [
            N('HB', 'Haemoglobin (Hb)', 'g/dL', 1, $HB),
            N('RBC', 'RBC Count', '10^12/L', 2, [
                'A 0d-28d 4.0 6.6', 'A 28d-6m 3.1 4.5', 'A 6m-6y 3.9 5.3', 'A 6y-18y 4.0 5.2', 'M 18y- 4.5 5.9', 'F 18y- 3.8 5.2']),
            N('HCT', 'Haematocrit (PCV)', '%', 1, $HCT),
            N('MCV', 'MCV', 'fL', 1, ['A 0d-28d 95 125', 'A 28d-6m 74 108', 'A 6m-6y 75 87', 'A 6y-18y 77 95', 'A 18y- 80 100']),
            N('MCH', 'MCH', 'pg', 1, ['A 0d-28d 30 42', 'A 28d-6m 25 35', 'A 6m-6y 24 30', 'A 6y-18y 25 33', 'A 18y- 27 33']),
            N('MCHC', 'MCHC', 'g/dL', 1, ['A 0d-28d 30 36', 'A 28d- 31.5 36']),
            N('RDWCV', 'RDW-CV', '%', 1, ['A 0d-28d 14.9 18.7', 'A 28d- 11.5 14.5']),
            N('RDWSD', 'RDW-SD', 'fL', 1, ['A 18y- 39 46']),
        ]),
        H('CBC-WBC', 'White Cell Count', [
            N('WBC', 'Total Leucocyte Count (TLC)', '10^9/L', 2, $WBC),
            N('NEUP', 'Neutrophils', '%', 1, $NEUP),
            N('LYMP', 'Lymphocytes', '%', 1, $LYMP),
            N('MONP', 'Monocytes', '%', 1, $MONP),
            N('EOSP', 'Eosinophils', '%', 1, $EOSP),
            N('BASP', 'Basophils', '%', 1, $BASP),
            N('NEUA', 'Absolute Neutrophil Count', '10^9/L', 2, $NEUA),
            N('LYMA', 'Absolute Lymphocyte Count', '10^9/L', 2, $LYMA),
            N('MONA', 'Absolute Monocyte Count', '10^9/L', 2, $MONA),
            N('EOSA', 'Absolute Eosinophil Count', '10^9/L', 2, $EOSA),
            N('BASA', 'Absolute Basophil Count', '10^9/L', 2, $BASA),
        ]),
        H('CBC-PLT', 'Platelets', [
            N('PLT', 'Platelet Count', '10^9/L', 0, $PLT),
            N('MPV', 'MPV', 'fL', 1, ['A 0d- 7.5 11.5']),
            N('PDW', 'PDW', 'fL', 1, ['A 0d- 9 17']),
            N('PLTCRIT', 'Plateletcrit (PCT)', '%', 2, ['A 0d- 0.15 0.40']),
        ]),
        X('CBC-COM', 'Comments / Morphology Remarks'),
    ], ['alias' => ['CBC', 'Complete Blood Picture', 'CP', 'Blood CP', 'Haemogram', 'Full blood count', 'FBC', 'Blood complete picture', 'DLC TLC'], 'method' => 'Automated haematology analyser (impedance / flow cytometry)', 'short' => 'CBC']),

    T('CBC-BASIC', 'Haemoglobin, TLC, Platelets (Basic CBC)', 'HEM-CBC', 'WB', 'EDTA', 4, [
        N('HB', 'Haemoglobin (Hb)', 'g/dL', 1, $HB),
        N('WBC', 'Total Leucocyte Count', '10^9/L', 2, $WBC),
        N('PLT', 'Platelet Count', '10^9/L', 0, $PLT),
    ], ['alias' => ['Hb TLC Platelets', 'Hb TLC PLT', 'Basic CBC']]),

    S('HB', 'Haemoglobin (Hb) only', 'HEM-CBC', 'WB', 'EDTA', 2, 'g/dL', 1, $HB, ['alias' => ['Hb', 'Hemoglobin', 'Haemoglobin', 'Haemoglobin level']]),
    S('PLT', 'Platelet Count only', 'HEM-CBC', 'WB', 'EDTA', 2, '10^9/L', 0, $PLT, ['alias' => ['Platelets', 'PLT count']]),
    S('TLC', 'Total Leucocyte Count (TLC) only', 'HEM-CBC', 'WB', 'EDTA', 2, '10^9/L', 2, $WBC, ['alias' => ['WBC count', 'TLC']]),
    S('PCV', 'Packed Cell Volume (PCV / Haematocrit)', 'HEM-CBC', 'WB', 'EDTA', 2, '%', 1, $HCT, ['alias' => ['Hct', 'Haematocrit']]),
    S('ESR', 'Erythrocyte Sedimentation Rate (ESR)', 'HEM-MISC', 'WB', 'ESRC', 4, 'mm/1st hr', 0, ['M 0d-50y 0 15', 'F 0d-50y 0 20', 'M 50y- 0 20', 'F 50y- 0 30'], ['method' => 'Westergren', 'alias' => ['ESR', 'Sed rate']]),
    T('RETIC', 'Reticulocyte Count', 'HEM-MISC', 'WB', 'EDTA', 6, [
        N('RETP', 'Reticulocytes', '%', 1, ['A 0d-28d 2.0 6.0', 'A 28d- 0.5 2.5']),
        N('RETA', 'Absolute Reticulocyte Count', '10^9/L', 0, ['A 28d- 25 100']),
    ], ['alias' => ['Retic count', 'Reticulocytes'], 'method' => 'New methylene blue smear / automated']),
    T('PBF', 'Peripheral Blood Film (PBF) Examination', 'HEM-MISC', 'WB', 'EDTA', 8, [
        X('PBF-RBC', 'RBC Morphology'), X('PBF-WBC', 'WBC Morphology'), X('PBF-PLT', 'Platelets'), X('PBF-PAR', 'Parasites'), X('PBF-IMP', 'Impression'),
    ], ['alias' => ['Blood film', 'Peripheral smear', 'PS', 'Blood picture', 'Film comment']]),
    T('DLC', 'Differential Leucocyte Count (DLC) only', 'HEM-CBC', 'WB', 'EDTA', 4, [
        N('NEUP', 'Neutrophils', '%', 0, $NEUP), N('LYMP', 'Lymphocytes', '%', 0, $LYMP), N('MONP', 'Monocytes', '%', 0, $MONP),
        N('EOSP', 'Eosinophils', '%', 0, $EOSP), N('BASP', 'Basophils', '%', 0, $BASP),
    ], ['alias' => ['DLC', 'Differential count']]),
    S('AEC', 'Absolute Eosinophil Count (AEC)', 'HEM-MISC', 'WB', 'EDTA', 4, '/uL', 0, ['A 0d- 40 440'], ['alias' => ['Eosinophil count']]),

    // Coagulation
    T('PT', 'Prothrombin Time (PT) with INR', 'HEM-COAG', 'PLS', 'CIT', 4, [
        N('PT-PAT', 'PT (Patient)', 'sec', 1, ['A 0d-28d 12.0 21.0 - 30', 'A 28d- 11.0 14.0 - 30']),
        N('PTC', 'PT (Control)', 'sec', 1, []),
        N('INR', 'INR', null, 2, ['A 0d-28d 0.8 1.7 - 5.0', 'A 28d- 0.8 1.2 - 5.0']),
    ], ['alias' => ['PT INR', 'Prothrombin time', 'INR', 'Protime'], 'method' => 'Clot detection (optical / mechanical)', 'prep' => 'Citrate tube must be filled to the mark (9:1 blood:citrate). Inform lab of warfarin therapy.']),
    T('APTT', 'Activated Partial Thromboplastin Time (APTT)', 'HEM-COAG', 'PLS', 'CIT', 4, [
        N('APTTT', 'APTT (Patient)', 'sec', 1, ['A 0d-28d 30 55 - 80', 'A 28d- 25 38 - 70']),
        N('APTTC', 'APTT (Control)', 'sec', 1, []),
    ], ['alias' => ['aPTT', 'PTTK', 'Partial thromboplastin time'], 'method' => 'Clot detection (optical / mechanical)']),
    T('BTCT', 'Bleeding Time & Clotting Time (BT/CT)', 'HEM-COAG', 'WB', 'PLN', 1, [
        N('BT', 'Bleeding Time', 'min', 1, ['A 0d- 2 7']), N('CT', 'Clotting Time', 'min', 1, ['A 0d- 4 10']),
    ], ['alias' => ['BT CT', 'Bleeding time', 'Clotting time'], 'method' => 'Duke / Lee-White', 'prep' => 'Bleeding time is a skin-puncture test read at the bedside (no tube); clotting time uses a fresh venous sample in a plain glass tube / syringe at 37 C. Both are obsolete screening tests: they do not predict bleeding risk, so interpret only with the clinician.']),
    S('DDIMER', 'D-Dimer (Quantitative)', 'HEM-COAG', 'PLS', 'CIT', 4, 'ng/mL FEU', 0, ['A 0d- 0 500'], ['alias' => ['D dimer', 'DDimer'], 'method' => 'Immunoturbidimetry / ELFA', 'prep' => 'Age-adjusted cut-off for VTE exclusion in patients over 50 years: age (years) x 10 ng/mL FEU. Citrate tube filled to the mark.']),
    S('FIBRINO', 'Fibrinogen', 'HEM-COAG', 'PLS', 'CIT', 4, 'mg/dL', 0, ['A 0d- 200 400 100 -'], ['alias' => ['Fibrinogen level'], 'method' => 'Clauss']),
    S('TT', 'Thrombin Time (TT)', 'HEM-COAG', 'PLS', 'CIT', 6, 'sec', 1, ['A 0d- 14 21']),
    T('MIXING', 'APTT Mixing Study', 'HEM-COAG', 'PLS', 'CIT', 24, [N('MIXT', 'APTT Patient', 'sec', 1, []), N('MIXM', 'APTT 1:1 Mix', 'sec', 1, []), X('MIXI', 'Interpretation')], ['out' => true]),
    S('FVIII', 'Factor VIII Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 1 -'], ['out' => true, 'alias' => ['Factor 8', 'Haemophilia A'], 'prep' => 'Haemophilia A severity: severe < 1%, moderate 1-5%, mild 5-40%. Value < 1% is a critical result.']),
    S('FIX', 'Factor IX Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 1 -'], ['out' => true, 'alias' => ['Factor 9', 'Haemophilia B'], 'prep' => 'Haemophilia B severity: severe < 1%, moderate 1-5%, mild 5-40%. Value < 1% is a critical result.']),
    S('VWF', 'von Willebrand Factor Antigen', 'HEM-COAG', 'PLS', 'CIT', 96, '%', 0, ['A 0d- 50 160 1 -'], ['out' => true, 'alias' => ['VWF', 'vWD', 'VWF Ag'], 'prep' => 'Blood group O has physiologically lower VWF (about 40-60%). Interpret with VWF activity (ristocetin cofactor) and Factor VIII.']),

    // Blood group & transfusion
    T('BG', 'Blood Group & Rh Factor', 'HEM-BG', 'WB', 'EDTA', 2, [
        O('ABO', 'ABO Group', ['A', 'B', 'AB', 'O']), O('RH', 'Rh (D) Factor', ['Positive', '!Negative']),
    ], ['alias' => ['Blood group', 'ABO Rh', 'Blood type', 'Rh typing'], 'method' => 'Slide / tube agglutination (forward & reverse grouping)']),
    T('DCT', 'Direct Coombs Test (DAT)', 'HEM-BG', 'WB', 'EDTA', 6, [O('DCT', 'Direct Coombs Test', ['Negative', '!Positive'], 'Negative')], ['alias' => ['DCT', 'Direct antiglobulin test', 'DAT'], 'method' => 'Tube / gel agglutination']),
    T('ICT', 'Indirect Coombs Test (ICT)', 'HEM-BG', 'SER', 'PLN', 6, [O('ICT', 'Indirect Coombs Test', ['Negative', '!Positive'], 'Negative'), X('ICTT', 'Titre')], ['alias' => ['ICT', 'Indirect antiglobulin test', 'IAT', 'Antibody screening'], 'method' => 'Tube / gel agglutination']),
    T('XMATCH', 'Cross-match (Compatibility Test)', 'HEM-BG', 'WB', 'EDTA', 2, [O('XM', 'Cross-match', ['Compatible', '!Incompatible'], 'Compatible')], ['alias' => ['Cross match', 'Compatibility']]),

    // Haemoglobinopathies / red cell disorders
    T('SICKLE', 'Sickle Cell Test (Solubility / Sickling)', 'HEM-HB', 'WB', 'EDTA', 6, [O('SCT', 'Sickling Test', ['Negative', '!Positive'], 'Negative')], ['alias' => ['Sickling test', 'HbS screen', 'Sickle cell screen']]),
    T('HBEP', 'Haemoglobin Electrophoresis (HPLC / Capillary)', 'HEM-HB', 'WB', 'EDTA', 48, [
        N('HBA', 'HbA', '%', 1, ['A 365d- 95 98']), N('HBA2', 'HbA2', '%', 1, ['A 365d- 2.0 3.5']),
        N('HBF', 'HbF', '%', 1, ['A 365d- 0 2.0']),
        N('HBS', 'HbS', '%', 1, ['A 365d- - - - -|Absent (0%)']), N('HBD', 'HbD', '%', 1, ['A 365d- - - - -|Absent (0%)']),
        N('HBE', 'HbE', '%', 1, ['A 365d- - - - -|Absent (0%)']), N('HBC', 'HbC', '%', 1, ['A 365d- - - - -|Absent (0%)']),
        X('HBVAR', 'Abnormal Variants (other / HbH / Hb Bart)'), X('HBINT', 'Interpretation (HbA2 is unreliable in iron deficiency; repeat after iron correction)'),
    ], ['alias' => ['Hb electrophoresis', 'Thalassemia screening', 'HPLC haemoglobin', 'Beta thal carrier', 'HbA2'], 'method' => 'HPLC / Capillary electrophoresis', 'out' => false, 'prep' => 'Interpret together with CBC & iron studies; avoid within 3 months of transfusion. HbA2 is falsely low in iron deficiency - repeat after correction before excluding beta-thalassaemia trait.']),
    S('G6PD', 'G6PD Quantitative', 'HEM-HB', 'WB', 'EDTA', 24, 'U/g Hb', 1, ['A 0d- 4.6 13.5'], ['alias' => ['G6PD', 'Glucose-6-phosphate dehydrogenase'], 'method' => 'Spectrophotometry / Fluorescent spot', 'prep' => 'Result unreliable during acute haemolysis or after recent transfusion.']),
    Q('G6PDQL', 'G6PD Screening (Qualitative)', 'HEM-HB', 'WB', 'EDTA', 24, ['Normal activity', '!Deficient', '!Intermediate'], 'Normal activity', ['alias' => ['G6PD screen', 'Fluorescent spot test']]),
    Q('OFT', 'Osmotic Fragility Test', 'HEM-HB', 'WB', 'HEP', 24, ['Normal', '!Increased fragility', '!Decreased fragility'], 'Normal', ['alias' => ['OFT', 'Red cell fragility']]),
    Q('HEINZ', 'Heinz Body Preparation', 'HEM-HB', 'WB', 'EDTA', 24, ['Not seen', '!Seen'], 'Not seen'),

    // Parasites
    T('MPICT', 'Malaria Parasite - Rapid Card (ICT)', 'HEM-PARA', 'WB', 'EDTA', 2, [
        O('MPICT', 'Malaria Antigen (ICT)', ['Negative', '!P. falciparum', '!P. vivax', '!Mixed (Pf + Pv)', '!Positive (pan)'], 'Negative'),
    ], ['alias' => ['MP card', 'Malaria card', 'Malaria ICT', 'Malaria rapid test'], 'method' => 'Immunochromatography (HRP2 / pLDH)']),
    T('MP', 'Malaria Parasite (MP) - Thick & Thin Film', 'HEM-PARA', 'WB', 'EDTA', 4, [
        O('MPRES', 'Malaria Parasite', ['Not seen', '!P. vivax seen', '!P. falciparum seen', '!P. malariae seen', '!P. ovale seen', '!Mixed infection seen'], 'Not seen'),
        X('MPDEN', 'Parasite Density / Stage'),
    ], ['alias' => ['MP', 'MP smear', 'Malarial parasite', 'Malaria film', 'Malaria parasite'], 'method' => 'Giemsa-stained thick & thin film microscopy']),
    Q('MFILARIA', 'Microfilaria (Blood Film)', 'HEM-PARA', 'WB', 'EDTA', 24, ['Not seen', '!Seen'], 'Not seen', ['alias' => ['Filaria', 'Mf', 'Microfilariae'], 'prep' => 'Night-time collection (10 pm - 2 am) is recommended for nocturnal periodicity.']),
    Q('LEISH', 'Leishmania (Blood / Marrow Smear)', 'HEM-PARA', 'BM', 'SLD', 48, ['LD bodies not seen', '!LD bodies seen'], 'LD bodies not seen', ['out' => true]),

    // Marrow
    T('BMA', 'Bone Marrow Aspirate Examination', 'HEM-MISC', 'BM', 'EDTA', 72, [
        X('BMA-C', 'Cellularity'), X('BMA-ER', 'Erythropoiesis'), X('BMA-MY', 'Myelopoiesis'), X('BMA-MK', 'Megakaryopoiesis'), X('BMA-IM', 'Impression'),
    ], ['alias' => ['BMA', 'Bone marrow', 'Marrow aspirate']]),
    T('BMB', 'Bone Marrow Trephine Biopsy', 'HEM-MISC', 'BM', 'FOR', 120, [X('BMB-R', 'Report')], ['alias' => ['BM biopsy', 'Trephine', 'BMT']]),
    T('FLOW', 'Flow Cytometry - Leukaemia / Lymphoma Panel', 'HEM-MISC', 'WB', 'EDTA', 72, [X('FLOW-P', 'Immunophenotype'), X('FLOW-I', 'Impression')], ['out' => true, 'alias' => ['Immunophenotyping', 'Flow cytometry', 'Leukemia panel']]),
    T('CD4', 'CD4 / CD8 Count', 'HEM-MISC', 'WB', 'EDTA', 48, [
        N('CD4A', 'CD4 Absolute Count', 'cells/uL', 0, ['A 6570d- 500 1500 200 -']), N('CD8A', 'CD8 Absolute Count', 'cells/uL', 0, ['A 6570d- 150 1000']),
        F('CD4R', 'CD4/CD8 Ratio', null, 2, '[CD4A]/[CD8A]', ['A 6570d- 1.0 3.0']),
    ], ['out' => true, 'alias' => ['CD4 count', 'T cell subsets']]),

    // ---- Added after domain review (section E): thrombophilia / special coagulation / haemolysis / transfusion ----
    T('LA', 'Lupus Anticoagulant (dRVVT Screen / Confirm)', 'HEM-COAG', 'PLS', 'CIT', 48, [
        N('DRVVTS', 'dRVVT Screen', 'sec', 1, ['A 18y- 31 44']), N('DRVVTC', 'dRVVT Confirm', 'sec', 1, ['A 18y- 30 40']),
        F('DRVVTR', 'Normalised dRVVT Ratio (Screen / Confirm)', null, 2, '[DRVVTS]/[DRVVTC]', ['A 18y- 0 1.2']), X('LA-INT', 'Interpretation'),
    ], ['out' => true, 'alias' => ['LA screen', 'Lupus anticoagulant', 'dRVVT', 'Anti-phospholipid coagulation test'], 'method' => 'dRVVT (clotting)', 'prep' => 'Double-centrifuged platelet-poor citrate plasma; not on heparin or DOAC if possible. Repeat positive result after 12 weeks.']),
    S('PROTC', 'Protein C Activity', 'HEM-COAG', 'PLS', 'CIT', 96, '%', 0, ['A 18y- 70 140'], ['out' => true, 'alias' => ['Protein C'], 'method' => 'Chromogenic', 'prep' => 'Not reliable during acute thrombosis, warfarin, DIC or liver disease.']),
    S('PROTS', 'Protein S (Free Antigen)', 'HEM-COAG', 'PLS', 'CIT', 96, '%', 0, ['M 18y- 70 140', 'F 18y- 55 123'], ['out' => true, 'alias' => ['Protein S'], 'prep' => 'Lower in pregnancy and on oestrogen; not reliable during acute thrombosis or warfarin.']),
    S('ATIII', 'Antithrombin III Activity', 'HEM-COAG', 'PLS', 'CIT', 96, '%', 0, ['A 18y- 80 120'], ['out' => true, 'alias' => ['AT III', 'Antithrombin', 'Thrombophilia antithrombin'], 'method' => 'Chromogenic', 'prep' => 'Falsely low on heparin and in acute thrombosis / DIC.']),
    S('FVII', 'Factor VII Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 1 -'], ['out' => true, 'alias' => ['Factor 7']]),
    S('FXI', 'Factor XI Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 1 -'], ['out' => true, 'alias' => ['Factor 11', 'Haemophilia C']]),
    S('FXII', 'Factor XII Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 1 -'], ['out' => true, 'alias' => ['Factor 12', 'Hageman factor']]),
    Q('FXIII', 'Factor XIII Screen (Clot Solubility)', 'HEM-COAG', 'PLS', 'CIT', 48, ['Clot stable (normal)', '!Clot dissolves (deficient)'], 'Clot stable (normal)', ['out' => true, 'alias' => ['Factor 13', 'Clot solubility test']]),
    Q('FIBMONO', 'Fibrin Monomer (Soluble Fibrin) - DIC Screen', 'HEM-COAG', 'PLS', 'CIT', 24, ['Negative', '!Positive'], 'Negative', ['out' => true, 'alias' => ['Soluble fibrin monomer', 'Fibrin monomers', 'DIC screen']]),
    S('ANTIXA', 'Anti-Xa Assay (Heparin / LMWH)', 'HEM-COAG', 'PLS', 'CIT', 24, 'IU/mL', 2, ['A 0d- - - - -|Therapeutic LMWH 0.5-1.0 IU/mL (4 h post-dose); prophylactic 0.2-0.5; UFH 0.3-0.7'], ['out' => true, 'alias' => ['Anti Xa', 'Heparin level', 'LMWH level'], 'method' => 'Chromogenic', 'prep' => 'Sample 4 hours after subcutaneous LMWH dose (peak).']),
    T('PFA', 'Platelet Function Analyser (PFA-100 Closure Time)', 'HEM-COAG', 'WB', 'CIT', 24, [
        N('PFACEPI', 'Collagen / Epinephrine Closure Time', 'sec', 0, ['A 18y- 84 160']), N('PFACADP', 'Collagen / ADP Closure Time', 'sec', 0, ['A 18y- 68 121']),
    ], ['out' => true, 'alias' => ['PFA-100', 'Platelet function test', 'Platelet function'], 'prep' => 'No aspirin / NSAID for 7-10 days; platelet count must be adequate.']),
    S('VWFRCO', 'von Willebrand Factor Activity (Ristocetin Cofactor)', 'HEM-COAG', 'PLS', 'CIT', 96, '%', 0, ['A 0d- 50 150 1 -'], ['out' => true, 'alias' => ['Ristocetin cofactor', 'VWF activity', 'VWF RCo']]),
    S('HAPTO', 'Haptoglobin', 'HEM-MISC', 'SER', 'SST', 24, 'mg/dL', 0, ['A 18y- 30 200'], ['alias' => ['Haptoglobin level', 'Haemolysis work-up'], 'method' => 'Immunoturbidimetry', 'prep' => 'Reduced in intravascular haemolysis; rises as an acute-phase reactant. Avoid haemolysed sample.']),
    S('FREEHB', 'Plasma Free Haemoglobin', 'HEM-MISC', 'PLS', 'HEP', 24, 'mg/dL', 1, ['A 0d- 0 5'], ['out' => true, 'alias' => ['Free Hb', 'Plasma haemoglobin'], 'prep' => 'Atraumatic venepuncture; separate plasma immediately.']),
    Q('WEAKD', 'Weak D (Du) Test', 'HEM-BG', 'WB', 'EDTA', 6, ['Negative (D-negative)', '!Positive (weak D)'], 'Negative (D-negative)', ['alias' => ['Du test', 'Weak D', 'Du']]),
    T('ABID', 'Red Cell Antibody Identification (Panel)', 'HEM-BG', 'SER', 'PLN', 24, [O('ABID-S', 'Antibody Screen', ['Negative', '!Positive'], 'Negative'), X('ABID-ID', 'Antibody Identified'), X('ABID-T', 'Titre'), X('ABID-C', 'Clinical Significance / Recommendation')], ['alias' => ['Antibody identification', 'Red cell antibody panel', 'Antibody ID panel']]),
    T('RHGENO', 'Rh Genotyping (RHD Zygosity / Weak D Genotype)', 'HEM-BG', 'WB', 'EDTA', 168, [X('RHGENO-R', 'RHD Genotype')], ['out' => true, 'alias' => ['RHD genotype', 'Rh genotype']]),
];
