<?php

require_once __DIR__.'/helpers.php';

return [
    T('CBC', 'Complete Blood Count (CBC) with Differential', 'HEM-CBC', 'WB', 'EDTA', 4, [
        H('CBC-RBC', 'Red Cell Indices', [
            N('HB', 'Haemoglobin (Hb)', 'g/dL', 1, [
                'A 0d-28d 14.0 24.0 9 25', 'A 28d-6m 9.5 13.5 7 20', 'A 6m-6y 11.0 14.0 7 20', 'A 6y-12y 11.5 15.5 7 20',
                'M 12y-18y 13.0 16.0 7 20', 'F 12y-18y 12.0 15.5 7 20', 'M 18y- 13.0 17.0 7 20', 'F 18y- 12.0 15.0 7 20']),
            N('RBC', 'RBC Count', '10^12/L', 2, [
                'A 0d-28d 4.0 6.6', 'A 28d-6m 3.1 4.5', 'A 6m-6y 3.9 5.3', 'A 6y-18y 4.0 5.2', 'M 18y- 4.5 5.9', 'F 18y- 3.8 5.2']),
            N('HCT', 'Haematocrit (PCV)', '%', 1, [
                'A 0d-28d 42 66 25 70', 'A 28d-6m 29 41 20 60', 'A 6m-6y 33 42 20 60', 'A 6y-12y 35 45 20 60',
                'M 12y-18y 38 49 20 60', 'F 12y-18y 36 46 20 60', 'M 18y- 40 52 20 60', 'F 18y- 36 46 20 60']),
            N('MCV', 'MCV', 'fL', 1, ['A 0d-28d 95 125', 'A 28d-6m 74 108', 'A 6m-6y 75 87', 'A 6y-18y 77 95', 'A 18y- 80 100']),
            N('MCH', 'MCH', 'pg', 1, ['A 0d-28d 30 42', 'A 28d-6m 25 35', 'A 6m-6y 24 30', 'A 6y-18y 25 33', 'A 18y- 27 33']),
            N('MCHC', 'MCHC', 'g/dL', 1, ['A 0d-28d 30 36', 'A 28d- 31.5 36']),
            N('RDWCV', 'RDW-CV', '%', 1, ['A 0d-28d 14.9 18.7', 'A 28d- 11.5 14.5']),
            N('RDWSD', 'RDW-SD', 'fL', 1, ['A 18y- 39 46']),
        ]),
        H('CBC-WBC', 'White Cell Count', [
            N('WBC', 'Total Leucocyte Count (TLC)', '10^9/L', 2, [
                'A 0d-28d 9.0 30.0 2.0 50', 'A 28d-1y 6.0 17.5 2.0 50', 'A 1y-6y 5.5 15.5 2.0 50', 'A 6y-12y 4.5 13.5 2.0 50', 'A 12y- 4.0 11.0 2.0 30']),
            N('NEUP', 'Neutrophils', '%', 1, ['A 0d-28d 32 62', 'A 28d-1y 15 45', 'A 1y-6y 25 55', 'A 6y-18y 35 65', 'A 18y- 40 75']),
            N('LYMP', 'Lymphocytes', '%', 1, ['A 0d-28d 26 36', 'A 28d-1y 45 75', 'A 1y-6y 35 65', 'A 6y-18y 25 55', 'A 18y- 20 45']),
            N('MONP', 'Monocytes', '%', 1, ['A 0d- 2 10']),
            N('EOSP', 'Eosinophils', '%', 1, ['A 0d- 1 6']),
            N('BASP', 'Basophils', '%', 1, ['A 0d- 0 2']),
            N('NEUA', 'Absolute Neutrophil Count', '10^9/L', 2, ['A 18y- 2.0 7.5 0.5 -']),
            N('LYMA', 'Absolute Lymphocyte Count', '10^9/L', 2, ['A 18y- 1.0 4.8']),
            N('MONA', 'Absolute Monocyte Count', '10^9/L', 2, ['A 18y- 0.2 1.0']),
            N('EOSA', 'Absolute Eosinophil Count', '10^9/L', 2, ['A 18y- 0.0 0.5']),
            N('BASA', 'Absolute Basophil Count', '10^9/L', 2, ['A 18y- 0.0 0.2']),
        ]),
        H('CBC-PLT', 'Platelets', [
            N('PLT', 'Platelet Count', '10^9/L', 0, ['A 0d-28d 150 450 20 1000', 'A 28d- 150 450 20 1000']),
            N('MPV', 'MPV', 'fL', 1, ['A 0d- 7.5 11.5']),
            N('PDW', 'PDW', 'fL', 1, ['A 0d- 9 17']),
            N('PCT', 'Plateletcrit (PCT)', '%', 2, ['A 0d- 0.15 0.40']),
        ]),
        X('CBC-COM', 'Comments / Morphology Remarks'),
    ], ['alias' => ['CBC', 'Complete Blood Picture', 'CP', 'Blood CP', 'Haemogram', 'Full blood count', 'FBC', 'Blood complete picture', 'DLC TLC'], 'method' => 'Automated haematology analyser (impedance / flow cytometry)', 'short' => 'CBC']),

    T('CBC-BASIC', 'Haemoglobin, TLC, Platelets (Basic CBC)', 'HEM-CBC', 'WB', 'EDTA', 4, [
        N('HB', 'Haemoglobin (Hb)', 'g/dL', 1, ['M 18y- 13.0 17.0 7 20', 'F 18y- 12.0 15.0 7 20', 'A 0d-18y 11.0 15.0 7 20']),
        N('WBC', 'Total Leucocyte Count', '10^9/L', 2, ['A 0d- 4.0 11.0 2.0 30']),
        N('PLT', 'Platelet Count', '10^9/L', 0, ['A 0d- 150 450 20 1000']),
    ], ['alias' => ['Hb TLC Platelets', 'Hb', 'Haemoglobin', 'Hemoglobin']]),

    S('HB', 'Haemoglobin (Hb) only', 'HEM-CBC', 'WB', 'EDTA', 2, 'g/dL', 1, ['M 18y- 13.0 17.0 7 20', 'F 18y- 12.0 15.0 7 20', 'A 0d-18y 11.0 15.0 7 20'], ['alias' => ['Hb', 'Hemoglobin', 'Haemoglobin level']]),
    S('PLT', 'Platelet Count only', 'HEM-CBC', 'WB', 'EDTA', 2, '10^9/L', 0, ['A 0d- 150 450 20 1000'], ['alias' => ['Platelets', 'PLT count']]),
    S('TLC', 'Total Leucocyte Count (TLC) only', 'HEM-CBC', 'WB', 'EDTA', 2, '10^9/L', 2, ['A 0d- 4.0 11.0 2.0 30'], ['alias' => ['WBC count', 'TLC']]),
    S('PCV', 'Packed Cell Volume (PCV / Haematocrit)', 'HEM-CBC', 'WB', 'EDTA', 2, '%', 1, ['M 18y- 40 52 20 60', 'F 18y- 36 46 20 60', 'A 0d-18y 33 45 20 60'], ['alias' => ['Hct', 'Haematocrit']]),
    S('ESR', 'Erythrocyte Sedimentation Rate (ESR)', 'HEM-MISC', 'WB', 'ESRC', 4, 'mm/1st hr', 0, ['M 0d-50y 0 15', 'F 0d-50y 0 20', 'M 50y- 0 20', 'F 50y- 0 30'], ['method' => 'Westergren', 'alias' => ['ESR', 'Sed rate']]),
    T('RETIC', 'Reticulocyte Count', 'HEM-MISC', 'WB', 'EDTA', 6, [
        N('RETP', 'Reticulocytes', '%', 1, ['A 0d-28d 2.0 6.0', 'A 28d- 0.5 2.5']),
        N('RETA', 'Absolute Reticulocyte Count', '10^9/L', 0, ['A 28d- 25 100']),
    ], ['alias' => ['Retic count', 'Reticulocytes'], 'method' => 'New methylene blue smear / automated']),
    T('PBF', 'Peripheral Blood Film (PBF) Examination', 'HEM-MISC', 'WB', 'EDTA', 8, [
        X('PBF-RBC', 'RBC Morphology'), X('PBF-WBC', 'WBC Morphology'), X('PBF-PLT', 'Platelets'), X('PBF-PAR', 'Parasites'), X('PBF-IMP', 'Impression'),
    ], ['alias' => ['Blood film', 'Peripheral smear', 'PS', 'Blood picture', 'Film comment']]),
    T('DLC', 'Differential Leucocyte Count (DLC) only', 'HEM-CBC', 'WB', 'EDTA', 4, [
        N('NEUP', 'Neutrophils', '%', 0, ['A 18y- 40 75']), N('LYMP', 'Lymphocytes', '%', 0, ['A 18y- 20 45']), N('MONP', 'Monocytes', '%', 0, ['A 18y- 2 10']),
        N('EOSP', 'Eosinophils', '%', 0, ['A 18y- 1 6']), N('BASP', 'Basophils', '%', 0, ['A 18y- 0 2']),
    ], ['alias' => ['DLC', 'Differential count']]),
    S('AEC', 'Absolute Eosinophil Count (AEC)', 'HEM-MISC', 'WB', 'EDTA', 4, '/uL', 0, ['A 0d- 40 440'], ['alias' => ['Eosinophil count']]),

    // Coagulation
    T('PT', 'Prothrombin Time (PT) with INR', 'HEM-COAG', 'PLS', 'CIT', 4, [
        N('PTT', 'PT (Patient)', 'sec', 1, ['A 0d- 11.0 14.0 - 30']),
        N('PTC', 'PT (Control)', 'sec', 1, []),
        N('INR', 'INR', null, 2, ['A 0d- 0.8 1.2 - 5.0']),
    ], ['alias' => ['PT INR', 'Prothrombin time', 'INR', 'Protime'], 'method' => 'Clot detection (optical / mechanical)', 'prep' => 'Citrate tube must be filled to the mark (9:1 blood:citrate). Inform lab of warfarin therapy.']),
    T('APTT', 'Activated Partial Thromboplastin Time (APTT)', 'HEM-COAG', 'PLS', 'CIT', 4, [
        N('APTTT', 'APTT (Patient)', 'sec', 1, ['A 0d- 25 38 - 70']),
        N('APTTC', 'APTT (Control)', 'sec', 1, []),
    ], ['alias' => ['aPTT', 'PTTK', 'Partial thromboplastin time'], 'method' => 'Clot detection (optical / mechanical)']),
    T('BTCT', 'Bleeding Time & Clotting Time (BT/CT)', 'HEM-COAG', 'WB', null, 1, [
        N('BT', 'Bleeding Time', 'min', 1, ['A 0d- 2 7']), N('CT', 'Clotting Time', 'min', 1, ['A 0d- 4 10']),
    ], ['alias' => ['BT CT', 'Bleeding time', 'Clotting time'], 'method' => 'Duke / Lee-White']),
    S('DDIMER', 'D-Dimer (Quantitative)', 'HEM-COAG', 'PLS', 'CIT', 4, 'ng/mL FEU', 0, ['A 0d- 0 500'], ['alias' => ['D dimer', 'DDimer'], 'method' => 'Immunoturbidimetry / ELFA']),
    S('FIBRINO', 'Fibrinogen', 'HEM-COAG', 'PLS', 'CIT', 4, 'mg/dL', 0, ['A 0d- 200 400 100 -'], ['alias' => ['Fibrinogen level'], 'method' => 'Clauss']),
    S('TT', 'Thrombin Time (TT)', 'HEM-COAG', 'PLS', 'CIT', 6, 'sec', 1, ['A 0d- 14 21']),
    T('MIXING', 'APTT Mixing Study', 'HEM-COAG', 'PLS', 'CIT', 24, [N('MIXT', 'APTT Patient', 'sec', 1, []), N('MIXM', 'APTT 1:1 Mix', 'sec', 1, []), X('MIXI', 'Interpretation')], ['out' => true]),
    S('FVIII', 'Factor VIII Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 -'], ['out' => true, 'alias' => ['Factor 8', 'Haemophilia A']]),
    S('FIX', 'Factor IX Assay', 'HEM-COAG', 'PLS', 'CIT', 72, '%', 0, ['A 0d- 50 150 -'], ['out' => true, 'alias' => ['Factor 9', 'Haemophilia B']]),
    S('VWF', 'von Willebrand Factor Antigen', 'HEM-COAG', 'PLS', 'CIT', 96, '%', 0, ['A 0d- 50 160 -'], ['out' => true, 'alias' => ['VWF', 'vWD']]),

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
        N('HBF', 'HbF', '%', 1, ['A 365d- 0 2.0']), X('HBVAR', 'Abnormal Variants (HbS / HbD / HbE / HbC)'), X('HBINT', 'Interpretation'),
    ], ['alias' => ['Hb electrophoresis', 'Thalassemia screening', 'HPLC haemoglobin', 'Beta thal carrier', 'HbA2'], 'method' => 'HPLC / Capillary electrophoresis', 'out' => false, 'prep' => 'Interpret together with CBC & iron studies; avoid within 3 months of transfusion.']),
    S('G6PD', 'G6PD Quantitative', 'HEM-HB', 'WB', 'EDTA', 24, 'U/g Hb', 1, ['A 0d- 4.6 13.5'], ['alias' => ['G6PD', 'Glucose-6-phosphate dehydrogenase'], 'method' => 'Spectrophotometry / Fluorescent spot', 'prep' => 'Result unreliable during acute haemolysis or after recent transfusion.']),
    Q('G6PDQL', 'G6PD Screening (Qualitative)', 'HEM-HB', 'WB', 'EDTA', 24, ['Normal activity', '!Deficient', '!Intermediate'], 'Normal activity', ['alias' => ['G6PD screen', 'Fluorescent spot test']]),
    Q('OFT', 'Osmotic Fragility Test', 'HEM-HB', 'WB', 'HEP', 24, ['Normal', '!Increased fragility', '!Decreased fragility'], 'Normal', ['alias' => ['OFT', 'Red cell fragility']]),
    Q('HAMS', 'Ham Test / Sucrose Lysis (PNH screen)', 'HEM-HB', 'WB', 'EDTA', 48, ['Negative', '!Positive'], 'Negative', ['out' => true]),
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
    Q('LEISH', 'Leishmania (Blood / Marrow Smear)', 'HEM-PARA', 'BM', 'EDTA', 48, ['LD bodies not seen', '!LD bodies seen'], 'LD bodies not seen', ['out' => true]),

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
];
